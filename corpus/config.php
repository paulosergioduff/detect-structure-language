<?php
declare(strict_types=1);
const CORPUS_DB = __DIR__ . '/data/catalog.sqlite';

function corpus_db(): PDO {
    $dir = dirname(CORPUS_DB);
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) throw new RuntimeException('Não foi possível criar corpus/data.');
    $db = new PDO('sqlite:' . CORPUS_DB);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $db->exec('PRAGMA foreign_keys = ON');
    $db->exec('PRAGMA journal_mode = WAL');
    $db->exec("CREATE TABLE IF NOT EXISTS series (
        id INTEGER PRIMARY KEY, slug TEXT NOT NULL UNIQUE, name TEXT NOT NULL,
        commercial_rank INTEGER, selection_group TEXT NOT NULL,
        tvmaze_id INTEGER, series_code TEXT, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
    );
    CREATE TABLE IF NOT EXISTS subtitles (
        id INTEGER PRIMARY KEY, series_id INTEGER NOT NULL REFERENCES series(id) ON DELETE CASCADE,
        title TEXT, season INTEGER, episode INTEGER, filename TEXT NOT NULL,
        local_path TEXT, source_url TEXT, source_name TEXT,
        discovered_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE(series_id, filename)
    );
    CREATE TABLE IF NOT EXISTS episodes (
        id INTEGER PRIMARY KEY, series_id INTEGER NOT NULL REFERENCES series(id) ON DELETE CASCADE,
        tvmaze_id INTEGER NOT NULL UNIQUE, season INTEGER NOT NULL, episode_number INTEGER NOT NULL,
        title TEXT NOT NULL, airdate TEXT, runtime INTEGER, episode_url TEXT,
        is_special INTEGER NOT NULL DEFAULT 0, episode_code TEXT,
        updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
    );
    CREATE TABLE IF NOT EXISTS subtitle_assets (
        id INTEGER PRIMARY KEY, sha256 TEXT NOT NULL UNIQUE, language TEXT NOT NULL DEFAULT 'en',
        format TEXT NOT NULL, original_filename TEXT NOT NULL, local_path TEXT NOT NULL,
        file_size INTEGER NOT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
    );
    CREATE TABLE IF NOT EXISTS episode_subtitle_assets (
        episode_id INTEGER NOT NULL REFERENCES episodes(id) ON DELETE CASCADE,
        asset_id INTEGER NOT NULL REFERENCES subtitle_assets(id) ON DELETE CASCADE,
        PRIMARY KEY(episode_id, asset_id)
    );
    CREATE TABLE IF NOT EXISTS subtitle_discoveries (
        id INTEGER PRIMARY KEY, episode_id INTEGER NOT NULL REFERENCES episodes(id) ON DELETE CASCADE,
        provider TEXT NOT NULL, provider_result_id TEXT NOT NULL, language TEXT NOT NULL DEFAULT 'en',
        release_name TEXT, filename TEXT, format TEXT, source_url TEXT,
        asset_id INTEGER REFERENCES subtitle_assets(id) ON DELETE SET NULL,
        discovered_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE(provider, provider_result_id)
    );
    CREATE INDEX IF NOT EXISTS idx_episodes_series ON episodes(series_id, season, episode_number);
    CREATE INDEX IF NOT EXISTS idx_discoveries_episode ON subtitle_discoveries(episode_id);
    CREATE INDEX IF NOT EXISTS idx_subtitles_series ON subtitles(series_id);
    CREATE INDEX IF NOT EXISTS idx_subtitles_discovered ON subtitles(discovered_at);");

    // Migrações idempotentes para o catálogo que já existe.
    $columns = $db->query('PRAGMA table_info(series)')->fetchAll(PDO::FETCH_COLUMN, 1);
    if (!in_array('tvmaze_id', $columns, true)) $db->exec('ALTER TABLE series ADD COLUMN tvmaze_id INTEGER');
    if (!in_array('series_code', $columns, true)) $db->exec('ALTER TABLE series ADD COLUMN series_code TEXT');
    $episodeColumns = $db->query('PRAGMA table_info(episodes)')->fetchAll(PDO::FETCH_COLUMN, 1);
    if (!in_array('episode_code', $episodeColumns, true)) $db->exec('ALTER TABLE episodes ADD COLUMN episode_code TEXT');
    $discoveryColumns = $db->query('PRAGMA table_info(subtitle_discoveries)')->fetchAll(PDO::FETCH_COLUMN, 1);
    if (!in_array('asset_id', $discoveryColumns, true)) $db->exec('ALTER TABLE subtitle_discoveries ADD COLUMN asset_id INTEGER REFERENCES subtitle_assets(id) ON DELETE SET NULL');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_discoveries_asset ON subtitle_discoveries(asset_id)');

    $seed = [
        ['the-simpsons','The Simpsons',1,'Animação'],
        ['friends','Friends',2,'Núcleo principal'],
        ['seinfeld','Seinfeld',3,'Núcleo principal'],
        ['the-big-bang-theory','The Big Bang Theory',4,'Núcleo principal'],
        ['cheers','Cheers',5,'Núcleo principal'],
        ['frasier','Frasier',6,'Núcleo principal'],
        ['modern-family','Modern Family',7,'Núcleo principal'],
        ['everybody-loves-raymond','Everybody Loves Raymond',8,'Núcleo principal'],
        ['two-and-a-half-men','Two and a Half Men',9,'Núcleo principal'],
        ['the-cosby-show','The Cosby Show',10,'Históricas'],
        ['home-improvement','Home Improvement',null,'Complementares'],
        ['that-70s-show',"That '70s Show",null,'Complementares'],
        ['the-office-us','The Office (US)',null,'Complementares'],
        ['parks-and-recreation','Parks and Recreation',null,'Complementares'],
        ['how-i-met-your-mother','How I Met Your Mother',null,'Complementares'],
        ['i-love-lucy','I Love Lucy',null,'Históricas'],
    ];
    $insert=$db->prepare('INSERT OR IGNORE INTO series(slug,name,commercial_rank,selection_group) VALUES(?,?,?,?)');
    foreach($seed as $row) $insert->execute($row);

    // Código estável da série; não depende do provedor que forneceu a legenda.
    $db->exec("UPDATE series SET series_code=upper(replace(slug,'-','_')) WHERE series_code IS NULL OR series_code=''");
    $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_series_code ON series(series_code)');
    // Código de episódio: FRIENDS-S01E01; especiais usam S00.
    $db->exec("UPDATE episodes SET episode_code=(
        SELECT series.series_code || '-S' || printf('%02d',episodes.season) || 'E' || printf('%02d',episodes.episode_number)
        FROM series WHERE series.id=episodes.series_id
    ) WHERE episode_code IS NULL OR episode_code=''");
    $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_episode_code ON episodes(episode_code)');
    $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_episode_number_per_series ON episodes(series_id,season,episode_number)');
    return $db;
}
function corpus_json(array $payload, int $status=200): never {
    http_response_code($status); header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES); exit;
}

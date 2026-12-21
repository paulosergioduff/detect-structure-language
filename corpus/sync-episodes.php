<?php
declare(strict_types=1);
require __DIR__ . '/config.php';

// IDs fixos para títulos ambíguos/relançamentos. Frasier é a série original de 1993;
// The Office (US) é a versão americana de 2005.
const TVMAZE_OVERRIDES = ['frasier' => 540, 'the-office-us' => 526];

function tvmaze_get(string $url): array {
    $context = stream_context_create(['http' => [
        'method' => 'GET', 'timeout' => 30,
        'header' => "User-Agent: HardEnglishCorpus/1.0 (episode catalogue)\r\nAccept: application/json\r\n"
    ]]);
    $body = @file_get_contents($url, false, $context);
    if ($body === false) throw new RuntimeException("Falha ao consultar TVmaze: {$url}");
    $data = json_decode($body, true);
    if (!is_array($data)) throw new RuntimeException("Resposta JSON inválida: {$url}");
    return $data;
}
function normalize_name(string $name): string {
    return strtolower(preg_replace('/[^a-z0-9]+/i', '', iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name) ?: $name));
}

$db = corpus_db();
$series = $db->query('SELECT id,slug,name,tvmaze_id FROM series ORDER BY id')->fetchAll();
$updateSeries = $db->prepare('UPDATE series SET tvmaze_id=? WHERE id=?');
$upsertEpisode = $db->prepare("INSERT INTO episodes
    (series_id,tvmaze_id,season,episode_number,title,airdate,runtime,episode_url,is_special,updated_at)
    VALUES (:series_id,:tvmaze_id,:season,:number,:title,:airdate,:runtime,:url,:special,CURRENT_TIMESTAMP)
    ON CONFLICT(tvmaze_id) DO UPDATE SET series_id=excluded.series_id,season=excluded.season,
    episode_number=excluded.episode_number,title=excluded.title,airdate=excluded.airdate,
    runtime=excluded.runtime,episode_url=excluded.episode_url,is_special=excluded.is_special,
    updated_at=CURRENT_TIMESTAMP");
$report = [];
$errors = [];
foreach ($series as $index => $show) {
    try {
        $tvmazeId = TVMAZE_OVERRIDES[$show['slug']] ?? $show['tvmaze_id'];
        if (!$tvmazeId) {
            $found = tvmaze_get('https://api.tvmaze.com/singlesearch/shows?q=' . rawurlencode($show['name']));
            if (normalize_name((string)($found['name'] ?? '')) !== normalize_name($show['name'])) {
                throw new RuntimeException("Correspondência de título não exata: " . ($found['name'] ?? 'sem nome'));
            }
            $country = $found['network']['country']['code'] ?? ($found['webChannel']['country']['code'] ?? null);
            if ($country !== null && $country !== 'US') throw new RuntimeException("Resultado não é produção dos EUA (país: {$country}).");
            $tvmazeId = (int)$found['id'];
        }
        if ((int)$show['tvmaze_id'] !== (int)$tvmazeId) $updateSeries->execute([$tvmazeId, $show['id']]);
        $episodes = tvmaze_get("https://api.tvmaze.com/shows/{$tvmazeId}/episodes?specials=1");
        $valid = array_values(array_filter($episodes, static fn($e) => isset($e['id'],$e['season'],$e['number'])));
        if (!$valid) throw new RuntimeException('TVmaze retornou zero episódios; catálogo existente preservado.');
        $db->beginTransaction();
        $ids = [];
        foreach ($valid as $episode) {
            $ids[] = (int)$episode['id'];
            $season = max(0, (int)$episode['season']);
            $upsertEpisode->execute([
                ':series_id'=>$show['id'], ':tvmaze_id'=>(int)$episode['id'], ':season'=>$season,
                ':number'=>max(0,(int)$episode['number']), ':title'=>(string)($episode['name'] ?? 'Untitled'),
                ':airdate'=>$episode['airdate'] ?? null, ':runtime'=>$episode['runtime'] ?? null,
                ':url'=>$episode['url'] ?? null, ':special'=>$season === 0 ? 1 : 0
            ]);
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $delete = $db->prepare("DELETE FROM episodes WHERE series_id=? AND tvmaze_id NOT IN ({$placeholders})");
        $delete->execute(array_merge([$show['id']], $ids));
        $db->commit();
        $report[] = ['series'=>$show['name'],'tvmaze_id'=>$tvmazeId,'episodes_received'=>count($valid)];
        echo sprintf("[%02d/%02d] %s: %d episódios catalogados (TVmaze #%d)\n", $index+1, count($series), $show['name'], count($valid), $tvmazeId);
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        $errors[] = ['series'=>$show['name'],'error'=>$e->getMessage()];
        fwrite(STDERR, "[ERRO] {$show['name']}: {$e->getMessage()}\n");
    }
    usleep(650000);
}
$total = (int)$db->query('SELECT COUNT(*) FROM episodes')->fetchColumn();
echo "\nTOTAL NO CATÁLOGO: {$total} episódios\n";
if ($errors) {
    echo "SÉRIES COM ERRO: " . count($errors) . "\n";
    exit(1);
}

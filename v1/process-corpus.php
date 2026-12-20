<?php
/**
 * Hard English v1 corpus processor.
 *
 * Builds 3-, 4- and 5-word windows from the bundled Friends/HIMYM corpus.
 * Phonetic flags are orthographic/lexical candidates, not IPA certainty.
 * Requires PHP 8.1+, PDO SQLite and ZipArchive.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

$projectRoot = dirname(__DIR__);
$seriesDir = $projectRoot . '/v0/series';
$dataDir = __DIR__ . '/data';
$dbPath = $dataDir . '/corpus.sqlite';

if (!is_dir($dataDir) && !mkdir($dataDir, 0775, true) && !is_dir($dataDir)) {
    throw new RuntimeException('Cannot create data directory: ' . $dataDir);
}
if (!class_exists('ZipArchive')) {
    throw new RuntimeException('PHP ZipArchive extension is required.');
}

$pdo = new PDO('sqlite:' . $dbPath);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('PRAGMA journal_mode = WAL');
$pdo->exec('PRAGMA synchronous = NORMAL');

$pdo->exec("
CREATE TABLE IF NOT EXISTS snapshot (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    structure TEXT NOT NULL UNIQUE,
    occurrences INTEGER NOT NULL DEFAULT 0,
    family INTEGER NOT NULL CHECK (family BETWEEN 3 AND 5),
    phonetic_cc_identical INTEGER NOT NULL DEFAULT 0,
    phonetic_cc_same_sound INTEGER NOT NULL DEFAULT 0,
    phonetic_cc_similar INTEGER NOT NULL DEFAULT 0,
    phonetic_affricate_exception INTEGER NOT NULL DEFAULT 0,
    phonetic_consonant_vowel INTEGER NOT NULL DEFAULT 0,
    phonetic_vowel_vowel INTEGER NOT NULL DEFAULT 0,
    phonetics INTEGER NOT NULL DEFAULT 0
)");
$pdo->exec("
CREATE TABLE IF NOT EXISTS corpus_sources (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    source TEXT NOT NULL UNIQUE,
    format TEXT NOT NULL,
    dialogue_units INTEGER NOT NULL DEFAULT 0,
    tokens INTEGER NOT NULL DEFAULT 0,
    windows INTEGER NOT NULL DEFAULT 0
)");
$pdo->exec('CREATE INDEX IF NOT EXISTS idx_snapshot_family_occurrences ON snapshot(family, occurrences DESC)');
$pdo->exec('CREATE INDEX IF NOT EXISTS idx_snapshot_phonetics ON snapshot(phonetics DESC)');

$pdo->beginTransaction();
$pdo->exec('DELETE FROM snapshot');
$pdo->exec('DELETE FROM corpus_sources');

$insert = $pdo->prepare("
INSERT INTO snapshot (
    structure, occurrences, family,
    phonetic_cc_identical, phonetic_cc_same_sound,
    phonetic_cc_similar, phonetic_affricate_exception,
    phonetic_consonant_vowel, phonetic_vowel_vowel, phonetics
) VALUES (
    :structure, 1, :family,
    :cc_identical, :cc_same_sound, :cc_similar, :affricate,
    :consonant_vowel, :vowel_vowel,
    (:cc_identical + :cc_same_sound + :cc_similar + :affricate + :consonant_vowel + :vowel_vowel)
)
ON CONFLICT(structure) DO UPDATE SET
    occurrences = snapshot.occurrences + 1,
    phonetic_cc_identical = MAX(snapshot.phonetic_cc_identical, excluded.phonetic_cc_identical),
    phonetic_cc_same_sound = MAX(snapshot.phonetic_cc_same_sound, excluded.phonetic_cc_same_sound),
    phonetic_cc_similar = MAX(snapshot.phonetic_cc_similar, excluded.phonetic_cc_similar),
    phonetic_affricate_exception = MAX(snapshot.phonetic_affricate_exception, excluded.phonetic_affricate_exception),
    phonetic_consonant_vowel = MAX(snapshot.phonetic_consonant_vowel, excluded.phonetic_consonant_vowel),
    phonetic_vowel_vowel = MAX(snapshot.phonetic_vowel_vowel, excluded.phonetic_vowel_vowel),
    phonetics =
        MAX(snapshot.phonetic_cc_identical, excluded.phonetic_cc_identical) +
        MAX(snapshot.phonetic_cc_same_sound, excluded.phonetic_cc_same_sound) +
        MAX(snapshot.phonetic_cc_similar, excluded.phonetic_cc_similar) +
        MAX(snapshot.phonetic_affricate_exception, excluded.phonetic_affricate_exception) +
        MAX(snapshot.phonetic_consonant_vowel, excluded.phonetic_consonant_vowel) +
        MAX(snapshot.phonetic_vowel_vowel, excluded.phonetic_vowel_vowel)
");

$insertSource = $pdo->prepare("
INSERT INTO corpus_sources (source, format, dialogue_units, tokens, windows)
VALUES (:source, :format, :units, :tokens, :windows)
");

function normalizeText($text)
{
    $text = str_replace(array("\xEF\xBB\xBF", "\r"), '', $text);
    if (!mb_check_encoding($text, 'UTF-8')) {
        $converted = @iconv('Windows-1252', 'UTF-8//IGNORE', $text);
        if ($converted !== false) {
            $text = $converted;
        }
    }
    return $text;
}

function dialogueUnits($content, $format)
{
    $content = normalizeText($content);
    $units = array();

    if ($format === 'srt') {
        $blocks = preg_split('/\R\s*\R/u', trim($content));
        foreach ($blocks as $block) {
            $lines = preg_split('/\R/u', $block);
            $textLines = array();
            foreach ($lines as $line) {
                $line = trim($line);
                if ($line === '' || preg_match('/^\d+$/', $line)) {
                    continue;
                }
                if (preg_match('/^\d{2}:\d{2}:\d{2}[,.]\d{3}\s+-->/u', $line)) {
                    continue;
                }
                $line = preg_replace('/<[^>]+>/', ' ', $line);
                $line = preg_replace('/^\s*[-–—]+\s*/u', '', $line);
                if ($line !== '') {
                    $textLines[] = $line;
                }
            }
            $unit = trim(implode(' ', $textLines));
            if ($unit !== '') {
                $units[] = $unit;
            }
        }
        return $units;
    }

    $lines = preg_split('/\R/u', $content);
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || preg_match('/^\s*[\*#]/u', $line)) {
            continue;
        }
        if (preg_match('/^[A-Za-z][A-Za-z0-9 .’\'-]*(?:\s+\[[^\]]+\])?:\s{1,}/u', $line)) {
            $line = preg_replace('/^[A-Za-z][A-Za-z0-9 .’\'-]*(?:\s+\[[^\]]+\])?:\s{1,}/u', '', $line, 1);
        }
        $line = preg_replace('/\[[^\]]*\]/u', ' ', $line);
        $line = trim($line);
        if ($line !== '') {
            $units[] = $line;
        }
    }
    return $units;
}

function tokenize($text)
{
    preg_match_all("/[a-z]+(?:['’][a-z]+)?/iu", mb_strtolower($text, 'UTF-8'), $matches);
    return array_map(function ($word) {
        return str_replace('’', "'", $word);
    }, $matches[0]);
}

require_once __DIR__ . '/phonetics.php';

function addSource($label, $content, $format, $insert, $insertSource)
{
    $units = dialogueUnits($content, $format);
    $tokenCount = 0;
    $windowCount = 0;

    foreach ($units as $unit) {
        $words = tokenize($unit);
        $wordCount = count($words);
        $tokenCount += $wordCount;

        for ($size = 3; $size <= 5; $size++) {
            for ($start = 0; $start <= $wordCount - $size; $start++) {
                $window = array_slice($words, $start, $size);
                $flags = detectPhonetics($window);
                $insert->execute(array(
                    ':structure' => implode(' ', $window),
                    ':family' => $size,
                    ':cc_identical' => $flags['cc_identical'],
                    ':cc_same_sound' => $flags['cc_same_sound'],
                    ':cc_similar' => $flags['cc_similar'],
                    ':affricate' => $flags['affricate'],
                    ':consonant_vowel' => $flags['consonant_vowel'],
                    ':vowel_vowel' => $flags['vowel_vowel']
                ));
                $windowCount++;
            }
        }
    }

    $insertSource->execute(array(
        ':source' => $label,
        ':format' => $format,
        ':units' => count($units),
        ':tokens' => $tokenCount,
        ':windows' => $windowCount
    ));

    return array('units' => count($units), 'tokens' => $tokenCount, 'windows' => $windowCount);
}

$sources = array();
$seenFriendsEpisodes = array();
$himymZip = $seriesDir . '/How-i-met-your-mother-dialouge-parser-master.zip';
$friendsZip = $seriesDir . '/Friends - season 1.en.zip';

if (is_file($himymZip)) {
    $zip = new ZipArchive();
    if ($zip->open($himymZip) === true) {
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (preg_match('~/data/[^/]+-annotated\.txt$~i', $name)) {
                $content = $zip->getFromIndex($i);
                if ($content !== false) {
                    $sources[] = array('HIMYM / ' . basename($name), $content, 'txt');
                }
            }
        }
        $zip->close();
    }
}

if (is_file($friendsZip)) {
    $zip = new ZipArchive();
    if ($zip->open($friendsZip) === true) {
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (!preg_match('/Friends - (1x\d+) - .+\.en\.srt$/i', $name, $match)) {
                continue;
            }
            if (stripos($name, 'SAiNTS') !== false || stripos($name, '720p') !== false) {
                continue;
            }
            $episodeKey = strtolower($match[1]);
            if (isset($seenFriendsEpisodes[$episodeKey])) {
                continue;
            }
            $seenFriendsEpisodes[$episodeKey] = true;
            $content = $zip->getFromIndex($i);
            if ($content !== false) {
                $sources[] = array('Friends / ' . basename($name), $content, 'srt');
            }
        }
        $zip->close();
    }
}

// Include standalone subtitle files only when their episode is not already in the ZIP corpus.
foreach (glob($seriesDir . '/*.srt') as $path) {
    $base = basename($path);
    if (preg_match('/(1x\d+)/i', $base, $match)) {
        $episodeKey = strtolower($match[1]);
        if (isset($seenFriendsEpisodes[$episodeKey])) {
            continue;
        }
        $seenFriendsEpisodes[$episodeKey] = true;
    }
    $sources[] = array('Standalone / ' . $base, file_get_contents($path), 'srt');
}

if (!$sources) {
    throw new RuntimeException('No supported corpus sources found in ' . $seriesDir);
}

$total = array('sources' => 0, 'units' => 0, 'tokens' => 0, 'windows' => 0);
foreach ($sources as $source) {
    $result = addSource($source[0], $source[1], $source[2], $insert, $insertSource);
    $total['sources']++;
    $total['units'] += $result['units'];
    $total['tokens'] += $result['tokens'];
    $total['windows'] += $result['windows'];
}

$pdo->commit();

$unique = (int) $pdo->query('SELECT COUNT(*) FROM snapshot')->fetchColumn();
$flagged = (int) $pdo->query('SELECT COUNT(*) FROM snapshot WHERE phonetics > 0')->fetchColumn();

echo "HARD ENGLISH — CORPUS PROCESSING\n";
echo "Database: " . $dbPath . "\n";
echo "Sources: " . $total['sources'] . "\n";
echo "Dialogue units: " . $total['units'] . "\n";
echo "Tokens: " . $total['tokens'] . "\n";
echo "Windows (3–5 words): " . $total['windows'] . "\n";
echo "Unique structures: " . $unique . "\n";
echo "Structures with phonetic candidates: " . $flagged . "\n";
echo "Done.\n";

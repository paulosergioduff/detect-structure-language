<?php
/*
 * Hard English — processa os roteiros e grava cada janela diretamente no MySQL.
 * Compatível com PHP 5.4.45.
 */
require_once __DIR__ . '/phonetics.php';
error_reporting(E_ALL);
set_time_limit(0);

function heFail($message) {
    fwrite(STDERR, "ERROR: " . $message . PHP_EOL);
    exit(1);
}

function heLoadConfig($path) {
    $values = array();
    if (!is_file($path)) return $values;
    $lines = file($path, FILE_IGNORE_NEW_LINES);
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || substr($line, 0, 1) === '#') continue;
        $position = strpos($line, '=');
        if ($position === false) continue;
        $key = trim(substr($line, 0, $position));
        $value = trim(substr($line, $position + 1));
        if (strlen($value) >= 2) {
            $first = substr($value, 0, 1);
            $last = substr($value, -1);
            if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
                $value = substr($value, 1, -1);
            }
        }
        $values[$key] = $value;
    }
    return $values;
}

function heConfigValue($key, $values, $default) {
    $environment = getenv($key);
    if ($environment !== false) return $environment;
    return isset($values[$key]) ? $values[$key] : $default;
}

function heNormalizeText($text) {
    $text = str_replace(array("\xEF\xBB\xBF", "\r"), '', $text);
    if (!mb_check_encoding($text, 'UTF-8')) {
        $converted = @iconv('Windows-1252', 'UTF-8//IGNORE', $text);
        if ($converted !== false) $text = $converted;
    }
    return $text;
}

function heCleanDialogueUnit($text) {
    $text = html_entity_decode($text, ENT_QUOTES, 'UTF-8');
    $text = str_replace("\xC2\xA0", ' ', $text);
    $text = preg_replace('/\[[^\]]*\]/u', ' ', $text);
    $text = preg_replace('/^\s*\([^)]*\)\s*/u', '', $text);
    $text = preg_replace('/^\s*(?:Written by|Transcribed by|Additional transcribing by|Note)\s*:.*$/iu', '', $text);
    $text = preg_replace('/^\s*[A-Za-z][A-Za-z0-9 .’\'-]*:\s*/u', '', $text, 1);
    $text = preg_replace('/\s+/u', ' ', trim($text));
    return trim($text);
}

function heNodeTextWithBreaks($node) {
    $text = '';
    foreach ($node->childNodes as $child) {
        if ($child->nodeType === XML_TEXT_NODE || $child->nodeType === XML_CDATA_SECTION_NODE) {
            $text .= $child->nodeValue;
        } elseif ($child->nodeType === XML_ELEMENT_NODE) {
            $tag = strtolower($child->nodeName);
            if ($tag === 'br') {
                $text .= "\n";
            } elseif (in_array($tag, array('p', 'div', 'li', 'blockquote', 'h1', 'h2', 'h3', 'hr'), true)) {
                $text .= "\n" . heNodeTextWithBreaks($child) . "\n";
            } else {
                $text .= heNodeTextWithBreaks($child);
            }
        }
    }
    return $text;
}

function heFriendsHtmlUnits($content) {
    $content = heNormalizeText($content);
    $previous = libxml_use_internal_errors(true);
    $dom = new DOMDocument('1.0', 'UTF-8');
    $loaded = $dom->loadHTML('<?xml encoding="UTF-8">' . $content);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    if (!$loaded) return array();

    $xpath = new DOMXPath($dom);
    $body = $xpath->query('//body')->item(0);
    if (!$body) $body = $dom->documentElement;
    $rawText = preg_replace('/\[[^\]]*\]/u', ' ', heNodeTextWithBreaks($body));
    $lines = preg_split('/\n+/u', $rawText);
    $units = array();
    foreach ($lines as $line) {
        $text = heCleanDialogueUnit($line);
        if ($text === '' || !preg_match('/[a-z]/i', $text)) continue;
        if (preg_match('/^(?:Written by|Transcribed by|Additional transcribing by|Teleplay by|Story by|Directed by|Note)\b/i', $text)) continue;
        if (preg_match('/^(?:OPENING TITLES|CLOSING CREDITS|END)$/i', $text)) continue;
        $units[] = $text;
    }
    return $units;
}

function heHimymTextUnits($content) {
    $content = heNormalizeText($content);
    $lines = preg_split('/\R/u', $content);
    $units = array();
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || preg_match('/^\s*[\*#]/u', $line)) continue;
        $line = preg_replace('/^[A-Za-z][A-Za-z0-9 .’\'-]*(?:\s+\[[^\]]+\])?:\s{1,}/u', '', $line, 1);
        $line = preg_replace('/\[[^\]]*\]/u', ' ', $line);
        $line = preg_replace('/\s+/u', ' ', trim($line));
        if ($line !== '' && preg_match('/[a-z]/i', $line)) $units[] = $line;
    }
    return $units;
}

function heTokenize($text) {
    preg_match_all("/[a-z]+(?:['’][a-z]+)?/iu", mb_strtolower($text, 'UTF-8'), $matches);
    return array_map(function ($word) {
        return str_replace('’', "'", $word);
    }, $matches[0]);
}

function heElapsed($started) {
    return number_format(microtime(true) - $started, 1) . 's';
}

if (isset($_SERVER["SCRIPT_FILENAME"]) && realpath($_SERVER["SCRIPT_FILENAME"]) === realpath(__FILE__)) {
$projectRoot = dirname(__DIR__);
$seriesRoot = $projectRoot . '/v0/series';
$dataDir = __DIR__ . '/data';
if (!is_dir($dataDir) && !mkdir($dataDir, 0775, true) && !is_dir($dataDir)) {
    heFail('Cannot create data directory.');
}

$config = heLoadConfig($projectRoot . '/.env');
$host = heConfigValue('DB_HOST', $config, 'thp-db');
$user = heConfigValue('DB_USER', $config, '');
$password = heConfigValue('DB_PASSWORD', $config, '');
$database = heConfigValue('DB_NAME', $config, 'thp_wordpress');
if ($user === '') heFail('DB_USER is empty. Configure .env.');

$db = @new mysqli($host, $user, $password, $database);
if ($db->connect_errno) heFail('MySQL connection failed: ' . $db->connect_error);
if (!$db->set_charset('utf8')) heFail('Could not set MySQL charset: ' . $db->error);

$lockResult = $db->query("SELECT GET_LOCK('hard_english_corpus_processor', 0)");
if (!$lockResult) heFail('Could not acquire processing lock: ' . $db->error);
$lockRow = $lockResult->fetch_row();
$lockResult->free();
if (!$lockRow || (int) $lockRow[0] !== 1) heFail('Another Hard English corpus process is already running.');


$schema = array();
$schema[] = "CREATE TABLE IF NOT EXISTS he_snapshot (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 series VARCHAR(35) CHARACTER SET utf8 COLLATE utf8_general_ci NOT NULL,
 structure VARCHAR(215) CHARACTER SET utf8 COLLATE utf8_general_ci NOT NULL,
 occurrences BIGINT UNSIGNED NOT NULL DEFAULT 0,
 family TINYINT UNSIGNED NOT NULL,
 phonetic_cc_identical TINYINT(1) NOT NULL DEFAULT 0,
 phonetic_cc_same_sound TINYINT(1) NOT NULL DEFAULT 0,
 phonetic_cc_similar TINYINT(1) NOT NULL DEFAULT 0,
 phonetic_affricate_exception TINYINT(1) NOT NULL DEFAULT 0,
 phonetic_consonant_vowel TINYINT(1) NOT NULL DEFAULT 0,
 phonetic_vowel_vowel TINYINT(1) NOT NULL DEFAULT 0,
 phonetics TINYINT UNSIGNED NOT NULL DEFAULT 0,
 PRIMARY KEY (id),
 UNIQUE KEY uq_snapshot_series_structure (series, structure),
 KEY idx_snapshot_series_family_occurrences (series, family, occurrences),
 KEY idx_snapshot_series_occurrences (series, occurrences),
 KEY idx_snapshot_series_phonetics (series, phonetics),
 KEY idx_snapshot_series_phonetics_occurrences (series, phonetics, occurrences),
 KEY idx_snapshot_structure (structure)
) ENGINE=InnoDB DEFAULT CHARSET=utf8";
$schema[] = "CREATE TABLE IF NOT EXISTS he_corpus_sources (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 series VARCHAR(35) CHARACTER SET utf8 COLLATE utf8_general_ci NOT NULL,
 source VARCHAR(220) CHARACTER SET utf8 COLLATE utf8_general_ci NOT NULL,
 format VARCHAR(12) NOT NULL,
 dialogue_units INT UNSIGNED NOT NULL DEFAULT 0,
 tokens BIGINT UNSIGNED NOT NULL DEFAULT 0,
 windows BIGINT UNSIGNED NOT NULL DEFAULT 0,
 PRIMARY KEY (id),
 UNIQUE KEY uq_corpus_source_series_source (series, source)
) ENGINE=InnoDB DEFAULT CHARSET=utf8";
$schema[] = "CREATE TABLE IF NOT EXISTS he_snapshot_global (
 structure VARCHAR(215) CHARACTER SET utf8 COLLATE utf8_general_ci NOT NULL,
 family TINYINT UNSIGNED NOT NULL,
 occurrences BIGINT UNSIGNED NOT NULL DEFAULT 0,
 phonetic_cc_identical TINYINT(1) NOT NULL DEFAULT 0,
 phonetic_cc_same_sound TINYINT(1) NOT NULL DEFAULT 0,
 phonetic_cc_similar TINYINT(1) NOT NULL DEFAULT 0,
 phonetic_affricate_exception TINYINT(1) NOT NULL DEFAULT 0,
 phonetic_consonant_vowel TINYINT(1) NOT NULL DEFAULT 0,
 phonetic_vowel_vowel TINYINT(1) NOT NULL DEFAULT 0,
 phonetics TINYINT UNSIGNED NOT NULL DEFAULT 0,
 PRIMARY KEY (structure),
 KEY idx_global_occurrences (occurrences),
 KEY idx_global_phonetics_occurrences (phonetics, occurrences),
 KEY idx_global_family_occurrences (family, occurrences)
) ENGINE=InnoDB DEFAULT CHARSET=utf8";
foreach ($schema as $statement) {
    if (!$db->query($statement)) heFail('Could not create schema: ' . $db->error);
}

$friendsDir = $seriesRoot . '/friends';
$himymDir = $seriesRoot . '/how';
if (!is_dir($friendsDir) || !is_dir($himymDir)) {
    heFail('Expected folders friends/ and how/ were not found.');
}
$sources = array();
$friendsFiles = glob($friendsDir . '/*.html');
sort($friendsFiles, SORT_STRING);
foreach ($friendsFiles as $path) {
    $base = basename($path);
    if (preg_match('/^\d{4}(?:-\d{4})?\.html$/i', $base)) {
        $sources[] = array('Friends', $base, 'html', $path);
    }
}
$himymFiles = glob($himymDir . '/*-annotated.txt');
sort($himymFiles, SORT_STRING);
foreach ($himymFiles as $path) {
    $sources[] = array('How I Met Your Mother', basename($path), 'txt', $path);
}
if (!$sources) heFail('No supported scripts found.');

$seriesNames = array('Friends', 'How I Met Your Mother');
$reset = in_array('--reset', $argv, true);
$limit = 0;
foreach ($argv as $argument) {
    if (preg_match('/^--limit=(\d+)$/', $argument, $match)) {
        $limit = (int) $match[1];
    }
}

$deleteSnapshot = $db->prepare('DELETE FROM he_snapshot WHERE series = ?');
$deleteSources = $db->prepare('DELETE FROM he_corpus_sources WHERE series = ?');
if (!$deleteSnapshot || !$deleteSources) heFail('Could not prepare cleanup statements: ' . $db->error);

$windowSql = 'INSERT INTO he_snapshot
 (series, structure, occurrences, family, phonetic_cc_identical, phonetic_cc_same_sound,
  phonetic_cc_similar, phonetic_affricate_exception, phonetic_consonant_vowel,
  phonetic_vowel_vowel, phonetics)
 VALUES (?, ?, 1, ?, ?, ?, ?, ?, ?, ?, ?)
 ON DUPLICATE KEY UPDATE
 occurrences = occurrences + 1,
 phonetic_cc_identical = GREATEST(phonetic_cc_identical, VALUES(phonetic_cc_identical)),
 phonetic_cc_same_sound = GREATEST(phonetic_cc_same_sound, VALUES(phonetic_cc_same_sound)),
 phonetic_cc_similar = GREATEST(phonetic_cc_similar, VALUES(phonetic_cc_similar)),
 phonetic_affricate_exception = GREATEST(phonetic_affricate_exception, VALUES(phonetic_affricate_exception)),
 phonetic_consonant_vowel = GREATEST(phonetic_consonant_vowel, VALUES(phonetic_consonant_vowel)),
 phonetic_vowel_vowel = GREATEST(phonetic_vowel_vowel, VALUES(phonetic_vowel_vowel)),
 phonetics = GREATEST(phonetics, VALUES(phonetics))';
$windowInsert = $db->prepare($windowSql);
$sourceInsert = $db->prepare('INSERT INTO he_corpus_sources
 (series, source, format, dialogue_units, tokens, windows)
 VALUES (?, ?, ?, ?, ?, ?)');
$recount = $db->prepare('UPDATE he_snapshot SET phonetics =
 phonetic_cc_identical + phonetic_cc_same_sound + phonetic_cc_similar +
 phonetic_affricate_exception + phonetic_consonant_vowel + phonetic_vowel_vowel
 WHERE series = ?');
if (!$windowInsert || !$sourceInsert || !$recount) heFail('Could not prepare database statements: ' . $db->error);

echo "HARD ENGLISH — DIRECT MYSQL PROCESSING (RESUMABLE)\n";
echo "PHP " . PHP_VERSION . "\n";
echo "Friends: " . count($friendsFiles) . " HTML files; canonical scripts selected.\n";
echo "How I Met Your Mother: " . count($himymFiles) . " annotated TXT files.\n";
echo "Total sources: " . count($sources) . "\n";
if ($reset) {
    if (!$db->query('START TRANSACTION')) heFail('Could not start reset transaction: ' . $db->error);
    foreach ($seriesNames as $seriesName) {
        $deleteSnapshot->bind_param('s', $seriesName);
        if (!$deleteSnapshot->execute()) {
            $db->rollback();
            heFail('Could not clear previous rows: ' . $deleteSnapshot->error);
        }
        $deleteSources->bind_param('s', $seriesName);
        if (!$deleteSources->execute()) {
            $db->rollback();
            heFail('Could not clear previous source list: ' . $deleteSources->error);
        }
    }
    if (!$db->commit()) heFail('Could not commit reset: ' . $db->error);
    if (!$db->query('TRUNCATE TABLE he_snapshot_global')) heFail('Could not clear global summary: ' . $db->error);
    @unlink($dataDir . '/processing.ok');
    @unlink($dataDir . '/processing.progress');
    echo "Previous Friends/HIMYM rows cleared. Starting fresh.\n";
}

$processed = array();
$processedResult = $db->query("SELECT series, source FROM he_corpus_sources WHERE series IN ('Friends', 'How I Met Your Mother')");
if (!$processedResult) heFail('Could not read completed source list: ' . $db->error);
while ($processedRow = $processedResult->fetch_assoc()) {
    $processed[$processedRow['series'] . "\0" . $processedRow['source']] = true;
}
$processedResult->free();

$pending = array();
foreach ($sources as $index => $sourceInfo) {
    $key = $sourceInfo[0] . "\0" . $sourceInfo[1];
    if (!isset($processed[$key])) {
        $pending[] = array($index, $sourceInfo);
    }
}
if ($limit > 0) $pending = array_slice($pending, 0, $limit);

echo "Already committed: " . count($processed) . "; this batch: " . count($pending) . ".\n";
flush();

$started = microtime(true);
$batchTotals = array('sources' => 0, 'units' => 0, 'tokens' => 0, 'windows' => 0);
if (count($pending) > 0 && !$db->query('TRUNCATE TABLE he_snapshot_global')) heFail('Could not clear stale global summary: ' . $db->error);
foreach ($pending as $batchEntry) {
    $index = $batchEntry[0];
    $sourceInfo = $batchEntry[1];
    $key = $sourceInfo[0] . "\0" . $sourceInfo[1];

    if (!$db->query('START TRANSACTION')) heFail('Could not start source transaction: ' . $db->error);
    try {
        $content = file_get_contents($sourceInfo[3]);
        if ($content === false) throw new Exception('Cannot read source: ' . $sourceInfo[3]);
        $units = $sourceInfo[2] === 'html' ? heFriendsHtmlUnits($content) : heHimymTextUnits($content);
        $tokens = 0;
        $windows = 0;

        foreach ($units as $unit) {
            $words = heTokenize($unit);
            $wordCount = count($words);
            $tokens += $wordCount;
            for ($size = 3; $size <= 5; $size++) {
                for ($start = 0; $start <= $wordCount - $size; $start++) {
                    $window = array_slice($words, $start, $size);
                    $structure = implode(' ', $window);
                    $flags = detectPhonetics($window);
                    $ccIdentical = (int) $flags['cc_identical'];
                    $ccSameSound = (int) $flags['cc_same_sound'];
                    $ccSimilar = (int) $flags['cc_similar'];
                    $affricate = (int) $flags['affricate'];
                    $consonantVowel = (int) $flags['consonant_vowel'];
                    $vowelVowel = (int) $flags['vowel_vowel'];
                    $phonetics = $ccIdentical + $ccSameSound + $ccSimilar + $affricate + $consonantVowel + $vowelVowel;
                    $windowInsert->bind_param('ssiiiiiiii', $sourceInfo[0], $structure, $size,
                        $ccIdentical, $ccSameSound, $ccSimilar, $affricate,
                        $consonantVowel, $vowelVowel, $phonetics);
                    if (!$windowInsert->execute()) throw new Exception('Insert failed in ' . $sourceInfo[1] . ': ' . $windowInsert->error);
                    $windows++;
                }
            }
        }

        $series = $sourceInfo[0];
        $source = $sourceInfo[1];
        $format = $sourceInfo[2];
        $unitCount = count($units);
        $sourceInsert->bind_param('sssiii', $series, $source, $format, $unitCount, $tokens, $windows);
        if (!$sourceInsert->execute()) throw new Exception('Could not register source ' . $source . ': ' . $sourceInsert->error);
        if (!$db->commit()) throw new Exception('Commit failed for ' . $source . ': ' . $db->error);
    } catch (Exception $exception) {
        $db->rollback();
        heFail($exception->getMessage());
    }

    $processed[$key] = true;
    $batchTotals['sources']++;
    $batchTotals['units'] += $unitCount;
    $batchTotals['tokens'] += $tokens;
    $batchTotals['windows'] += $windows;
    printf("[%03d/%03d] %-25s %-22s units=%5d tokens=%7d windows=%8d elapsed=%s\n",
        $index + 1, count($sources), $series, $source, $unitCount, $tokens, $windows, heElapsed($started));
    flush();
}

$completed = 0;
foreach ($sources as $sourceInfo) {
    $key = $sourceInfo[0] . "\0" . $sourceInfo[1];
    if (isset($processed[$key])) $completed++;
}
$remaining = count($sources) - $completed;

if ($remaining === 0) {
    if (!$db->query('START TRANSACTION')) heFail('Could not start final calculation: ' . $db->error);
    foreach ($seriesNames as $seriesName) {
        $recount->bind_param('s', $seriesName);
        if (!$recount->execute()) {
            $db->rollback();
            heFail('Could not recalculate phonetics: ' . $recount->error);
        }
    }

    if (!$db->commit()) heFail('Could not commit final phonetics calculation: ' . $db->error);
    if (!$db->query('TRUNCATE TABLE he_snapshot_global')) heFail('Could not clear global summary: ' . $db->error);
    $globalInsertSql = 'INSERT INTO he_snapshot_global
      (structure, family, occurrences, phonetic_cc_identical, phonetic_cc_same_sound,
       phonetic_cc_similar, phonetic_affricate_exception, phonetic_consonant_vowel,
       phonetic_vowel_vowel, phonetics)
      SELECT structure, MAX(family), SUM(occurrences),
       MAX(phonetic_cc_identical), MAX(phonetic_cc_same_sound),
       MAX(phonetic_cc_similar), MAX(phonetic_affricate_exception),
       MAX(phonetic_consonant_vowel), MAX(phonetic_vowel_vowel),
       MAX(phonetic_cc_identical)+MAX(phonetic_cc_same_sound)+
       MAX(phonetic_cc_similar)+MAX(phonetic_affricate_exception)+
       MAX(phonetic_consonant_vowel)+MAX(phonetic_vowel_vowel)
      FROM he_snapshot GROUP BY structure';
    if (!$db->query($globalInsertSql)) heFail('Could not rebuild global summary: ' . $db->error);
    $stats = $db->query("SELECT COUNT(*), SUM(dialogue_units), SUM(tokens), SUM(windows) FROM he_corpus_sources WHERE series IN ('Friends', 'How I Met Your Mother')");
    if (!$stats) heFail('Could not calculate final totals: ' . $db->error);
    $totals = $stats->fetch_row();
    $marker = 'sources=' . (int) $totals[0] . PHP_EOL .
        'units=' . (int) $totals[1] . PHP_EOL .
        'tokens=' . (int) $totals[2] . PHP_EOL .
        'windows=' . (int) $totals[3] . PHP_EOL .
        'finished_at=' . date('c') . PHP_EOL;
    file_put_contents($dataDir . '/processing.ok', $marker);
    @unlink($dataDir . '/processing.progress');
    echo "\nPROCESSING COMPLETE\n";
    echo "Sources: " . (int) $totals[0] . "\n";
    echo "Dialogue units: " . (int) $totals[1] . "\n";
    echo "Tokens: " . (int) $totals[2] . "\n";
    echo "Windows (3–5 words): " . (int) $totals[3] . "\n";
} else {
    $progress = 'completed_sources=' . $completed . PHP_EOL .
        'total_sources=' . count($sources) . PHP_EOL .
        'remaining_sources=' . $remaining . PHP_EOL .
        'batch_sources=' . $batchTotals['sources'] . PHP_EOL .
        'batch_units=' . $batchTotals['units'] . PHP_EOL .
        'batch_tokens=' . $batchTotals['tokens'] . PHP_EOL .
        'batch_windows=' . $batchTotals['windows'] . PHP_EOL .
        'updated_at=' . date('c') . PHP_EOL;
    file_put_contents($dataDir . '/processing.progress', $progress);
    echo "\nBATCH COMPLETE\n";
    echo "Committed this batch: " . $batchTotals['sources'] . " sources; remaining: " . $remaining . ".\n";
    echo "Batch windows: " . $batchTotals['windows'] . "\n";
}

$db->query("SELECT RELEASE_LOCK('hard_english_corpus_processor')");
$db->close();


}

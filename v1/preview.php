<?php
function hePreviewLoadEnv($path) {
    $values = array();
    if (!is_file($path)) return $values;
    $lines = file($path);
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#') continue;
        $position = strpos($line, '=');
        if ($position === false) continue;
        $key = trim(substr($line, 0, $position));
        $value = trim(substr($line, $position + 1));
        if (strlen($value) >= 2 && (($value[0] === '"' && substr($value, -1) === '"') || ($value[0] === "'" && substr($value, -1) === "'"))) {
            $value = substr($value, 1, -1);
        }
        $values[$key] = $value;
    }
    return $values;
}

function hePreviewConfigValue($key, $values, $defaultValue) {
    $environmentValue = getenv($key);
    if ($environmentValue !== false && $environmentValue !== '') return $environmentValue;
    return isset($values[$key]) ? $values[$key] : $defaultValue;
}

$config = hePreviewLoadEnv(dirname(__DIR__) . '/.env');
$dbHost = hePreviewConfigValue('DB_HOST', $config, 'thp-db');
$dbUser = hePreviewConfigValue('DB_USER', $config, '');
$dbPassword = hePreviewConfigValue('DB_PASSWORD', $config, '');
$dbName = hePreviewConfigValue('DB_NAME', $config, '');

if ($dbUser === '' || $dbName === '') {
    http_response_code(503);
    exit('Configuração MySQL incompleta. Verifique DB_USER e DB_NAME no .env.');
}

$db = @new mysqli($dbHost, $dbUser, $dbPassword, $dbName);
if ($db->connect_errno) {
    http_response_code(503);
    exit('Não foi possível conectar ao MySQL: ' . htmlspecialchars($db->connect_error, ENT_QUOTES, 'UTF-8'));
}
$db->set_charset('utf8');

$isSeriesDatabase = true;
$seriesOptions = array();
$seriesResult = $db->query('SELECT DISTINCT series FROM he_corpus_sources ORDER BY series');
if (!$seriesResult) {
    http_response_code(503);
    exit('As tabelas do Hard English ainda não estão disponíveis: ' . htmlspecialchars($db->error, ENT_QUOTES, 'UTF-8'));
}
while ($seriesRow = $seriesResult->fetch_assoc()) $seriesOptions[] = $seriesRow['series'];
$seriesResult->free();

$seriesFilter = 'all';
if (isset($_GET['series']) && in_array($_GET['series'], $seriesOptions, true)) {
    $seriesFilter = $_GET['series'];
}
$tableName = $seriesFilter === 'all' ? 'he_snapshot_global' : 'he_snapshot';
$baseWhere = $seriesFilter === 'all' ? '' : " WHERE series = '" . $db->real_escape_string($seriesFilter) . "'";

$family = isset($_GET['family']) ? (int) $_GET['family'] : 0;
if (!in_array($family, array(3, 4, 5), true)) $family = 0;
$minPhonetics = isset($_GET['min_phonetics']) ? (int) $_GET['min_phonetics'] : 0;
if ($minPhonetics < 0) $minPhonetics = 0;
if ($minPhonetics > 6) $minPhonetics = 6;
$order = isset($_GET['order']) && $_GET['order'] === 'phonetics' ? 'phonetics' : 'occurrences';

$metricSql = 'SELECT COUNT(*) AS structures,
 COALESCE(SUM(occurrences), 0) AS occurrences,
 COALESCE(SUM(phonetics > 0), 0) AS flagged,
 COALESCE(SUM(phonetic_cc_identical), 0) AS cc_identical,
 COALESCE(SUM(phonetic_cc_same_sound), 0) AS cc_same_sound,
 COALESCE(SUM(phonetic_cc_similar), 0) AS cc_similar,
 COALESCE(SUM(phonetic_affricate_exception), 0) AS affricate_exception,
 COALESCE(SUM(phonetic_consonant_vowel), 0) AS consonant_vowel,
 COALESCE(SUM(phonetic_vowel_vowel), 0) AS vowel_vowel,
 COALESCE(SUM(phonetic_cc_identical * occurrences), 0) AS cc_identical_occurrences,
 COALESCE(SUM(phonetic_cc_same_sound * occurrences), 0) AS cc_same_sound_occurrences,
 COALESCE(SUM(phonetic_cc_similar * occurrences), 0) AS cc_similar_occurrences,
 COALESCE(SUM(phonetic_affricate_exception * occurrences), 0) AS affricate_exception_occurrences,
 COALESCE(SUM(phonetic_consonant_vowel * occurrences), 0) AS consonant_vowel_occurrences,
 COALESCE(SUM(phonetic_vowel_vowel * occurrences), 0) AS vowel_vowel_occurrences
 FROM ' . $tableName . $baseWhere;
$metricResult = $db->query($metricSql);
if (!$metricResult) {
    http_response_code(503);
    exit('A consulta do corpus falhou: ' . htmlspecialchars($db->error, ENT_QUOTES, 'UTF-8'));
}
$metrics = $metricResult->fetch_assoc();
$totalStructures = (int) $metrics['structures'];
$totalOccurrences = (int) $metrics['occurrences'];
$flaggedStructures = (int) $metrics['flagged'];
$categoryOccurrences = array(
    'cc_identical' => (int)$metrics['cc_identical_occurrences'],
    'cc_same_sound' => (int)$metrics['cc_same_sound_occurrences'],
    'cc_similar' => (int)$metrics['cc_similar_occurrences'],
    'affricate_exception' => (int)$metrics['affricate_exception_occurrences'],
    'consonant_vowel' => (int)$metrics['consonant_vowel_occurrences'],
    'vowel_vowel' => (int)$metrics['vowel_vowel_occurrences']
);
$categoryTotals = array(
    'cc_identical' => (int) $metrics['cc_identical'],
    'cc_same_sound' => (int) $metrics['cc_same_sound'],
    'cc_similar' => (int) $metrics['cc_similar'],
    'affricate_exception' => (int) $metrics['affricate_exception'],
    'consonant_vowel' => (int) $metrics['consonant_vowel'],
    'vowel_vowel' => (int) $metrics['vowel_vowel']
);

$sourceSql = 'SELECT * FROM he_corpus_sources';
if ($seriesFilter !== 'all') $sourceSql .= " WHERE series = '" . $db->real_escape_string($seriesFilter) . "'";
$sourceSql .= ' ORDER BY series, source';
$sourceResult = $db->query($sourceSql);
$sourceRows = array();
if ($sourceResult) {
    while ($sourceRow = $sourceResult->fetch_assoc()) $sourceRows[] = $sourceRow;
    $sourceResult->free();
}

$where = array();
if ($seriesFilter !== 'all') $where[] = "series = '" . $db->real_escape_string($seriesFilter) . "'";
if ($family > 0) $where[] = 'family = ' . $family;
if ($minPhonetics > 0) $where[] = 'phonetics >= ' . $minPhonetics;
$sql = 'SELECT * FROM ' . $tableName;
if (count($where)) $sql .= ' WHERE ' . implode(' AND ', $where);
$sql .= ' ORDER BY ' . $order . ' DESC, structure ASC LIMIT 100';
$result = $db->query($sql);
$rows = array();
if (!$result) {
    http_response_code(503);
    exit('A consulta das estruturas falhou: ' . htmlspecialchars($db->error, ENT_QUOTES, 'UTF-8'));
}
while ($row = $result->fetch_assoc()) $rows[] = $row;
$result->free();

$totalSources = count($sourceRows);
$totalDialogueUnits = 0;
$totalTokens = 0;
foreach ($sourceRows as $sourceRow) {
    $totalDialogueUnits += (int)$sourceRow['dialogue_units'];
    $totalTokens += (int)$sourceRow['tokens'];
}

$columns = array(
    'phonetic_cc_identical' => 'CC iguais',
    'phonetic_cc_same_sound' => 'Mesmo fonema',
    'phonetic_cc_similar' => 'CC semelhantes',
    'phonetic_affricate_exception' => 'Exceção /tʃ dʒ/',
    'phonetic_consonant_vowel' => 'C + V',
    'phonetic_vowel_vowel' => 'V + V'
);

$processingStatus = 'Processamento ainda não concluído.';
$processingOk = __DIR__ . '/data/processing.ok';
$processingProgress = __DIR__ . '/data/processing.progress';
if (is_file($processingOk)) {
    $processingStatus = 'Concluído — ' . str_replace(PHP_EOL, ' · ', trim(file_get_contents($processingOk)));
} elseif (is_file($processingProgress)) {
    $processingStatus = 'Parcial — ' . str_replace(PHP_EOL, ' · ', trim(file_get_contents($processingProgress)));
}

function h($value) {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}
?>
<!doctype html>
<html lang="pt-br">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Hard English — Corpus preview</title>
<style>
:root { color-scheme: light; font-family: system-ui, sans-serif; }
body { margin: 0; padding: 28px; background: #f4f6f8; color: #17212b; }
main { max-width: 1500px; margin: auto; }
h1 { margin: 0 0 6px; }
small, .muted { color: #5c6873; }
.cards { display: grid; grid-template-columns: repeat(auto-fit,minmax(170px,1fr)); gap: 12px; margin: 22px 0; }
.card, section { background: white; border: 1px solid #dce2e7; border-radius: 9px; padding: 16px; }
.metric { display: block; font-size: 1.7rem; font-weight: 700; margin-top: 5px; }
form { display: flex; flex-wrap: wrap; gap: 12px; align-items: end; margin: 18px 0; }
label { display: grid; gap: 5px; font-size: .9rem; }
select, input, button { padding: 8px 10px; border: 1px solid #b9c3cc; border-radius: 6px; background: white; }
button { cursor: pointer; background: #17212b; color: white; }
table { width: 100%; border-collapse: collapse; font-size: .88rem; }
th, td { padding: 9px 8px; border-bottom: 1px solid #e4e9ed; text-align: left; }
th { position: sticky; top: 0; background: #f8fafb; }
td.num { text-align: right; font-variant-numeric: tabular-nums; }
.yes { color: #087443; font-weight: 700; }
.no { color: #9aa4ad; }
.table-wrap { overflow: auto; max-height: 72vh; }
.sources { columns: 2; }
.sources li { margin: 5px 0; overflow-wrap: anywhere; }
.note { margin: 14px 0; padding: 12px; border-left: 4px solid #b58a25; background: #fff8e6; }
@media (max-width: 700px) { body { padding: 12px; } .sources { columns: 1; } }
</style>
</head>
<body>
<main>
<h1>Hard English — corpus processado</h1>
<p class="muted">Janelas de 3 a 5 palavras. A seleção de série permite comparar cada corpus separadamente ou consultar a união.</p>
<p class="muted"><strong>Estado:</strong> <?= h($processingStatus) ?></p>

<div class="cards">
  <div class="card">Estruturas únicas<span class="metric"><?= number_format($totalStructures, 0, ',', '.') ?></span></div>
  <div class="card">Ocorrências contabilizadas<span class="metric"><?= number_format($totalOccurrences, 0, ',', '.') ?></span></div>
  <div class="card">Estruturas com fonética detectada<span class="metric"><?= number_format($flaggedStructures, 0, ',', '.') ?></span></div>
  <div class="card">Fontes processadas<span class="metric"><?= count($sourceRows) ?></span></div>
  <div class="card">Tokens processados<span class="metric"><?= number_format($totalTokens, 0, ',', '.') ?></span></div>
</div>

<div class="note">
<strong>Como ler:</strong> cada coluna fonética é booleana. <code>phonetics</code> soma quantas famílias distintas foram encontradas em pelo menos uma ocorrência daquela sequência. Não é ainda uma nota de dificuldade.
</div>

<section>
<h2>Famílias fonéticas detectadas</h2>
<p class="muted">Estruturas distintas contam padrões únicos; ocorrências contam quantas janelas do corpus receberam a marca. Uma estrutura pode aparecer em mais de uma família.</p>
<table>
<thead><tr><th>Família</th><th>Estruturas distintas</th><th>Ocorrências</th></tr></thead>
<tbody>
<?php foreach ($columns as $field => $label): ?>
<tr><td><?= h($label) ?></td><td class="num"><?= number_format((int) $categoryTotals[substr($field, 9)], 0, ',', '.') ?></td><td class="num"><?= number_format((int) $categoryOccurrences[substr($field, 9)], 0, ',', '.') ?></td></tr>
<?php endforeach; ?>
</tbody>
</table>
</section>

<form method="get">
<?php if ($isSeriesDatabase): ?>
<label>Série
<select name="series">
<option value="all" <?= $seriesFilter === 'all' ? 'selected' : '' ?>>Todas as séries</option>
<?php foreach ($seriesOptions as $seriesOption): ?>
<option value="<?= h($seriesOption) ?>" <?= $seriesFilter === $seriesOption ? 'selected' : '' ?>><?= h($seriesOption) ?></option>
<?php endforeach; ?>
</select>
</label>
<?php endif; ?>
<label>Família
<select name="family">
<option value="0">Todas</option>
<?php foreach (array(3,4,5) as $n): ?>
<option value="<?= $n ?>" <?= $family === $n ? 'selected' : '' ?>><?= $n ?> palavras</option>
<?php endforeach; ?>
</select>
</label>
<label>Phonetics mínimo
<select name="min_phonetics">
<?php foreach (array(0,1,2,3,4,5,6) as $n): ?>
<option value="<?= $n ?>" <?= $minPhonetics === $n ? 'selected' : '' ?>><?= $n ?></option>
<?php endforeach; ?>
</select>
</label>
<label>Ordenar por
<select name="order">
<option value="occurrences" <?= $order === 'occurrences' ? 'selected' : '' ?>>Frequência</option>
<option value="phonetics" <?= $order === 'phonetics' ? 'selected' : '' ?>>Phonetics</option>
</select>
</label>
<button type="submit">Aplicar</button>
<a href="preview.php">Limpar</a>
</form>

<section>
<h2>Estruturas (máximo 100)</h2>
<div class="table-wrap">
<table>
<thead><tr>
<th>Estrutura</th><th>Família</th><th>Ocorrências</th>
<?php foreach ($columns as $label): ?><th><?= h($label) ?></th><?php endforeach; ?>
<th>Phonetics</th>
</tr></thead>
<tbody>
<?php foreach ($rows as $row): ?>
<tr>
<td><?= h($row['structure']) ?></td>
<td class="num"><?= (int) $row['family'] ?></td>
<td class="num"><?= number_format((int) $row['occurrences'], 0, ',', '.') ?></td>
<?php foreach ($columns as $field => $label): ?>
<td class="<?= $row[$field] ? 'yes' : 'no' ?>"><?= $row[$field] ? 'true' : 'false' ?></td>
<?php endforeach; ?>
<td class="num"><strong><?= (int) $row['phonetics'] ?></strong></td>
</tr>
<?php endforeach; ?>
<?php if (!$rows): ?><tr><td colspan="10">Nenhum registro corresponde aos filtros.</td></tr><?php endif; ?>
</tbody>
</table>
</div>
</section>

<section style="margin-top:18px">
<h2>Fontes incluídas</h2>
<ul class="sources">
<?php foreach ($sourceRows as $source): ?>
<li><?= h($source['source']) ?> — <?= h($source['format']) ?>; <?= number_format((int) $source['tokens'], 0, ',', '.') ?> palavras; <?= number_format((int) $source['windows'], 0, ',', '.') ?> janelas.</li>
<?php endforeach; ?>
</ul>
</section>
</main>
</body>
</html>

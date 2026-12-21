const fs = require('node:fs');
const path = require('node:path');
const { execFileSync, spawnSync } = require('node:child_process');

const corpusRoot = path.resolve(__dirname, '../..');
const hardEnglishRoot = path.resolve(corpusRoot, '..', '..');
const keyFile = path.join(hardEnglishRoot, 'wizie.txt');
const ledgerFile = path.join(__dirname, '../wyzie-episode-ledger.json');
const usageFile = path.join(__dirname, '../wyzie-usage.json');
const downloadRoot = path.join(corpusRoot, 'downloads-wyzie-episodes');
const importer = path.join(corpusRoot, 'import-season-archive.php');
const API = 'https://sub.wyzie.io';
const DELAY_MS = 10000;
const DAILY_CREDIT_LIMIT = 800;

const imdbIds = {
  'the-simpsons': 'tt0096697', friends: 'tt0108778', seinfeld: 'tt0098904',
  'the-big-bang-theory': 'tt0898266', cheers: 'tt0083399', frasier: 'tt0106004',
  'modern-family': 'tt1442437', 'everybody-loves-raymond': 'tt0115167',
  'two-and-a-half-men': 'tt0369179', 'the-cosby-show': 'tt0086687',
  'home-improvement': 'tt0101120', 'that-70s-show': 'tt0165598',
  'the-office-us': 'tt0386676', 'parks-and-recreation': 'tt1266020',
  'how-i-met-your-mother': 'tt0460649', 'i-love-lucy': 'tt0043208'
};

const sleep = ms => new Promise(resolve => setTimeout(resolve, ms));
const episodeKey = x => `${x.slug}:S${String(x.season).padStart(2, '0')}:E${String(x.episode_number).padStart(2, '0')}`;
let lastHttpAt = 0;

function readJson(file, fallback) {
  if (!fs.existsSync(file)) return fallback;
  try { return JSON.parse(fs.readFileSync(file, 'utf8')); }
  catch { throw new Error('JSON inválido: ' + file + '. O arquivo foi preservado.'); }
}
function atomicJson(file, value) {
  const temp = file + '.tmp';
  fs.writeFileSync(temp, JSON.stringify(value, null, 2) + '\n', { mode: 0o600 });
  fs.renameSync(temp, file);
}
function getUsage() {
  const today = new Date().toISOString().slice(0, 10);
  const old = readJson(usageFile, {});
  return old.date === today ? old : { date: today, credits: 0 };
}
function reserveCredits(amount) {
  const usage = getUsage();
  if (usage.credits + amount > DAILY_CREDIT_LIMIT)
    throw new Error(`Limite local Wyzie: ${usage.credits}+${amount}/${DAILY_CREDIT_LIMIT} créditos UTC.`);
  usage.credits += amount;
  atomicJson(usageFile, usage);
}
async function waitForSlot() {
  const elapsed = Date.now() - lastHttpAt;
  if (lastHttpAt && elapsed < DELAY_MS) await sleep(DELAY_MS - elapsed);
  lastHttpAt = Date.now();
}
function getPendingEpisodes() {
  const php = "require 'config.php'; $db=corpus_db(); " +
    "$sql=\"SELECT s.slug,s.name,e.id AS episode_id,e.season,e.episode_number,e.title,e.episode_code " +
    "FROM episodes e JOIN series s ON s.id=e.series_id WHERE e.season>0 " +
    "AND NOT EXISTS (SELECT 1 FROM episode_subtitle_assets a WHERE a.episode_id=e.id) " +
    "ORDER BY s.id,e.season,e.episode_number\"; " +
    "echo json_encode($db->query($sql)->fetchAll(PDO::FETCH_ASSOC), JSON_UNESCAPED_UNICODE);";
  return JSON.parse(execFileSync('php', ['-r', php], { cwd: corpusRoot, encoding: 'utf8' }));
}
function getArgs() {
  const args = { dryRun: process.argv.includes('--dry-run'), series: null, maxSeasons: Infinity };
  for (const arg of process.argv.slice(2)) {
    if (arg.startsWith('--series=')) args.series = arg.slice(9);
    if (arg.startsWith('--max-seasons=')) args.maxSeasons = Number(arg.slice(14));
  }
  if (!(args.maxSeasons === Infinity || (Number.isInteger(args.maxSeasons) && args.maxSeasons > 0)))
    throw new Error('--max-seasons deve ser um inteiro positivo.');
  if (args.series && !imdbIds[args.series]) throw new Error('Slug de série desconhecido: ' + args.series);
  return args;
}
function groupBySeason(rows, ledger) {
  const groups = new Map();
  for (const row of rows) {
    const key = `${row.slug}:S${String(row.season).padStart(2, '0')}`;
    const record = ledger.episodes[episodeKey(row)];
    const needsSearch = !record;
    const needsDownload = record?.searchState === 'found' && !record.downloadAttempted;
    if (!needsSearch && !needsDownload) continue;
    if (!groups.has(key)) groups.set(key, { slug: row.slug, name: row.name, season: Number(row.season), rows: [] });
    groups.get(key).rows.push(row);
  }
  return [...groups.values()];
}
async function searchSeason(apiKey, group, rows, ledger) {
  const episodes = rows.map(row => Number(row.episode_number)).sort((a, b) => a - b);
  const batchKey = `search:${group.slug}:S${group.season}:E${episodes.join(',')}`;
  if (ledger.requests[batchKey]) {
    console.log('Consulta já reservada anteriormente; não será repetida.');
    return;
  }
  reserveCredits(episodes.length);
  ledger.requests[batchKey] = { state: 'reserved', episodes, at: new Date().toISOString() };
  for (const row of rows) ledger.episodes[episodeKey(row)] = {
    searchState: 'reserved', searchBatch: batchKey, searchAttemptedAt: new Date().toISOString()
  };
  atomicJson(ledgerFile, ledger);

  const params = new URLSearchParams({
    id: imdbIds[group.slug], season: String(group.season), episodes: episodes.join(','),
    language: 'en', format: 'srt', key: apiKey
  });
  await waitForSlot();
  const response = await fetch(`${API}/search/season?${params}`, {
    headers: { Accept: 'application/json' }, signal: AbortSignal.timeout(120000)
  });
  ledger.requests[batchKey] = {
    ...ledger.requests[batchKey], state: 'responded', httpStatus: response.status,
    cost: Number(response.headers.get('x-wyzie-cost') || episodes.length), at: new Date().toISOString()
  };
  if (response.status === 404) {
    for (const row of rows) ledger.episodes[episodeKey(row)].searchState = 'no_result';
    atomicJson(ledgerFile, ledger);
    console.log('Wyzie: nenhuma legenda encontrada para os episódios consultados.');
    return;
  }
  if (response.status === 429 || response.status === 503) {
    for (const row of rows) ledger.episodes[episodeKey(row)].searchState = 'search_failed';
    atomicJson(ledgerFile, ledger);
    throw new Error(`Wyzie HTTP ${response.status}; fila interrompida sem repetir a consulta.`);
  }
  if (!response.ok) {
    for (const row of rows) ledger.episodes[episodeKey(row)].searchState = 'search_failed';
    atomicJson(ledgerFile, ledger);
    throw new Error(`Wyzie respondeu HTTP ${response.status}; consulta registrada e não será repetida.`);
  }
  const data = await response.json();
  const byEpisode = new Map((Array.isArray(data.results) ? data.results : []).map(item => [Number(item.episode), item]));
  for (const row of rows) {
    const record = ledger.episodes[episodeKey(row)];
    const result = byEpisode.get(Number(row.episode_number));
    if (result?.ok && result.subtitle?.url) {
      if (new URL(result.subtitle.url).hostname !== 'sub.wyzie.io') {
        record.searchState = 'invalid_url';
        continue;
      }
      record.searchState = 'found';
      record.subtitleUrl = result.subtitle.url;
      record.subtitleId = String(result.subtitle.id || '');
      record.format = String(result.subtitle.format || 'srt').toLowerCase();
      record.source = String(result.subtitle.source || '');
      record.release = String(result.subtitle.release || '');
    } else {
      record.searchState = result?.status === 'pending' ? 'pending' : 'no_result';
    }
    record.searchCompletedAt = new Date().toISOString();
  }
  atomicJson(ledgerFile, ledger);
  console.log(`Wyzie: ${data.found || 0}/${episodes.length} encontradas; custo informado: ${data.cost ?? 'não informado'}.`);
}
async function downloadEpisode(row, ledger) {
  const key = episodeKey(row), record = ledger.episodes[key];
  const dir = path.join(downloadRoot, row.slug, `season-${String(row.season).padStart(2, '0')}`);
  const filename = `S${String(row.season).padStart(2, '0')}E${String(row.episode_number).padStart(2, '0')}.srt`;
  const destination = path.join(dir, filename);
  if (fs.existsSync(destination) && fs.statSync(destination).size > 0) {
    record.downloadAttempted = true; record.downloadState = 'downloaded';
    atomicJson(ledgerFile, ledger); return;
  }
  if (record.downloadAttempted || record.searchState !== 'found') return;
  reserveCredits(1);
  record.downloadAttempted = true; record.downloadState = 'reserved';
  record.downloadAttemptedAt = new Date().toISOString();
  atomicJson(ledgerFile, ledger);

  await waitForSlot();
  const response = await fetch(record.subtitleUrl, {
    headers: { Accept: 'text/plain, application/octet-stream' }, signal: AbortSignal.timeout(120000)
  });
  record.downloadHttpStatus = response.status;
  if (response.status === 429 || response.status === 503) {
    record.downloadState = 'failed'; atomicJson(ledgerFile, ledger);
    throw new Error(`Download Wyzie HTTP ${response.status}; fila interrompida sem retry.`);
  }
  if (!response.ok) {
    record.downloadState = 'failed'; atomicJson(ledgerFile, ledger);
    console.log(`Download ${row.episode_code}: HTTP ${response.status}; não será repetido.`);
    return;
  }
  const bytes = Buffer.from(await response.arrayBuffer());
  const start = bytes.subarray(0, Math.min(bytes.length, 200)).toString('utf8').trimStart();
  if (!bytes.length || start.startsWith('<!DOCTYPE html') || start.startsWith('<html')) {
    record.downloadState = 'invalid_content'; atomicJson(ledgerFile, ledger);
    console.log(`Download ${row.episode_code}: conteúdo vazio/HTML; não será repetido.`);
    return;
  }
  fs.mkdirSync(dir, { recursive: true });
  const temp = destination + '.part';
  fs.writeFileSync(temp, bytes, { mode: 0o600 }); fs.renameSync(temp, destination);
  record.downloadState = 'downloaded'; record.localFile = filename;
  record.downloadedAt = new Date().toISOString(); atomicJson(ledgerFile, ledger);
  console.log(`Baixada: ${row.episode_code}`);
}
function importDownloaded(group, rows) {
  const dir = path.join(downloadRoot, group.slug, `season-${String(group.season).padStart(2, '0')}`);
  const files = [], mapping = [];
  for (const row of rows) {
    const filename = `S${String(group.season).padStart(2, '0')}E${String(row.episode_number).padStart(2, '0')}.srt`;
    const fullPath = path.join(dir, filename);
    if (!fs.existsSync(fullPath) || fs.statSync(fullPath).size === 0) continue;
    files.push(fullPath); mapping.push({ name: filename, season: Number(group.season), episode: Number(row.episode_number) });
  }
  if (!files.length) return;
  const archive = path.join(dir, `wyzie-season-${String(group.season).padStart(2, '0')}.zip`);
  const mappingFile = path.join(dir, 'wyzie-mapping.json');
  fs.rmSync(archive, { force: true });
  const zipped = spawnSync('zip', ['-q', '-j', archive, ...files], { encoding: 'utf8' });
  if (zipped.status !== 0) throw new Error('Falha ao empacotar arquivos Wyzie: ' + (zipped.stderr || zipped.stdout));
  fs.writeFileSync(mappingFile, JSON.stringify(mapping, null, 2) + '\n');
  const sourceUrl = `${API}/search/season?id=${imdbIds[group.slug]}&season=${group.season}&language=en&format=srt`;
  const prefix = `wyzie:${imdbIds[group.slug]}:season:${group.season}`;
  const result = spawnSync('php', [
    importer, group.slug, String(group.season), 'wyzie.io', prefix, archive, sourceUrl, mappingFile
  ], { cwd: corpusRoot, encoding: 'utf8' });
  if (result.stdout) process.stdout.write(result.stdout);
  if (result.stderr) process.stderr.write(result.stderr);
  if (result.error) throw result.error;
  if (result.status !== 0) throw new Error('Importador terminou com código ' + result.status);
}
async function main() {
  const args = getArgs();
  if (!fs.existsSync(keyFile)) throw new Error('Chave Wyzie não encontrada: ' + keyFile);
  const apiKey = fs.readFileSync(keyFile, 'utf8').trim();
  if (!/^wyzie-[A-Za-z0-9_-]{20,}$/.test(apiKey))
    throw new Error('A chave em wizie.txt não tem o formato esperado; conteúdo não exibido.');

  const ledger = readJson(ledgerFile, { version: 1, episodes: {}, requests: {} });
  const allPending = getPendingEpisodes();
  const pending = args.series ? allPending.filter(row => row.slug === args.series) : allPending;
  const groups = groupBySeason(pending, ledger).slice(0, args.maxSeasons);
  console.log(`Wyzie: ${pending.length} episódios sem legenda no banco.`);
  console.log(`Temporadas com buscas/downloads ainda possíveis: ${groups.length}.`);
  console.log('Pausa mínima entre requisições HTTP: 10 segundos; nenhuma tentativa é repetida.');
  console.log(`Limite local conservador: ${DAILY_CREDIT_LIMIT} créditos/dia UTC.`);
  if (args.dryRun) {
    for (const group of groups)
      console.log(`${group.slug} S${String(group.season).padStart(2, '0')}: ${group.rows.map(row => row.episode_code).join(', ')}`);
    return;
  }

  for (let index = 0; index < groups.length; index++) {
    const group = groups[index];
    console.log(`\n[${index + 1}/${groups.length}] ${group.name} — temporada ${group.season}`);
    const toSearch = group.rows.filter(row => !ledger.episodes[episodeKey(row)]);
    if (toSearch.length) {
      try { await searchSeason(apiKey, group, toSearch, ledger); }
      catch (error) {
        console.error('BUSCA DA TEMPORADA:', error.message);
        if (/HTTP 429|HTTP 503|Limite local/.test(error.message)) throw error;
      }
    }
    for (const row of group.rows) {
      try { await downloadEpisode(row, ledger); }
      catch (error) {
        console.error(`${row.episode_code}: ${error.message}`);
        if (/HTTP 429|HTTP 503|Limite local/.test(error.message)) throw error;
      }
    }
    try { importDownloaded(group, group.rows); }
    catch (error) { console.error('IMPORTAÇÃO:', error.message); }
  }
  const usage = getUsage();
  console.log(`\nPROCESSAMENTO CONCLUÍDO. Créditos locais reservados em ${usage.date}: ${usage.credits}/${DAILY_CREDIT_LIMIT}.`);
}
main().catch(error => {
  console.error('\nFILA INTERROMPIDA:', error.message);
  process.exitCode = 1;
});

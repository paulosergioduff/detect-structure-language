const fs = require('node:fs');
const path = require('node:path');
const { execFileSync, spawnSync } = require('node:child_process');

const corpusRoot = path.resolve(__dirname, '../..');
const projectRoot = path.resolve(corpusRoot, '..');
const keyFile = path.resolve(projectRoot, '../api-key-free.txt');
const usageFile = path.join(__dirname, '../subdl-usage.json');
const downloadRoot = path.join(corpusRoot, 'downloads-subdl');
const importer = path.join(corpusRoot, 'import-season-archive.php');

const DAILY_REQUEST_LIMIT = 2000;
const DAILY_DOWNLOAD_LIMIT = 250;
const SEASON_DELAY_MS = 10000;

const seriesOrder = [
  'the-simpsons', 'seinfeld', 'the-big-bang-theory', 'cheers', 'frasier',
  'modern-family', 'everybody-loves-raymond', 'two-and-a-half-men',
  'the-cosby-show', 'that-70s-show', 'the-office-us', 'parks-and-recreation',
  'how-i-met-your-mother', 'home-improvement', 'i-love-lucy'
];
const searchTitles = { 'the-office-us': 'The Office' };

const sleep = ms => new Promise(resolve => setTimeout(resolve, ms));
const normalize = value => String(value || '').normalize('NFD')
  .replace(/[\u0300-\u036f]/g, '').toLowerCase().replace(/[^a-z0-9]+/g, ' ').trim();

function readUsage() {
  const today = new Date().toISOString().slice(0, 10);
  let usage = { date: today, requests: 0, downloads: 0 };
  if (fs.existsSync(usageFile)) {
    try {
      const saved = JSON.parse(fs.readFileSync(usageFile, 'utf8'));
      if (saved.date === today) usage = { ...usage, ...saved };
    } catch {
      throw new Error('Contador diário SUBDL inválido; não será zerado automaticamente.');
    }
  }
  return usage;
}

function consumeBudget(kind) {
  const usage = readUsage();
  const limit = kind === 'requests' ? DAILY_REQUEST_LIMIT : DAILY_DOWNLOAD_LIMIT;
  if (usage[kind] >= limit) {
    throw new Error('Limite diário SUBDL atingido: ' + usage[kind] + '/' + limit +
      ' ' + kind + '. Retome em outro dia UTC.');
  }
  usage[kind]++;
  const temporary = usageFile + '.tmp';
  fs.writeFileSync(temporary, JSON.stringify(usage, null, 2) + '\n', { mode: 0o600 });
  fs.renameSync(temporary, usageFile);
}

function getSeasonInventory() {
  const php = "require 'config.php';\n" +
    "$db=corpus_db();\n" +
    "$sql=\"SELECT s.slug,s.name,e.season,COUNT(*) AS episode_count, " +
    "SUM(CASE WHEN EXISTS(SELECT 1 FROM episode_subtitle_assets a WHERE a.episode_id=e.id) " +
    "THEN 1 ELSE 0 END) AS covered_count FROM episodes e JOIN series s ON s.id=e.series_id " +
    "WHERE e.season>0 GROUP BY s.id,e.season ORDER BY s.id,e.season\";\n" +
    "echo json_encode($db->query($sql)->fetchAll(PDO::FETCH_ASSOC));";
  const output = execFileSync('php', ['-r', php], { cwd: corpusRoot, encoding: 'utf8' });
  return JSON.parse(output);
}

function findMatchingShow(data, expectedTitle) {
  const results = Array.isArray(data.results) ? data.results : [];
  if (results.length === 0) return true;
  const expected = normalize(expectedTitle);
  return results.some(item => {
    const actual = normalize(item.name);
    return actual === expected || actual.includes(expected) || expected.includes(actual);
  });
}

async function searchSeason(apiKey, title, season) {
  const params = new URLSearchParams({
    api_key: apiKey, film_name: title, type: 'tv',
    season_number: String(season), languages: 'EN',
    full_season: '1', unpack: '1', subs_per_page: '30'
  });
  consumeBudget('requests');
  const response = await fetch('https://api.subdl.com/api/v1/subtitles?' + params.toString(), {
    headers: { Accept: 'application/json' },
    signal: AbortSignal.timeout(45000)
  });
  if (response.status === 429 || response.status === 503) {
    const retryAfter = response.headers.get('retry-after');
    throw new Error('SUBDL HTTP ' + response.status +
      (retryAfter ? '; Retry-After: ' + retryAfter : '') + '. Fila interrompida sem retry.');
  }
  if (!response.ok) throw new Error('SUBDL respondeu HTTP ' + response.status + '.');
  const data = await response.json();
  if (data.status === false) throw new Error('SUBDL informou erro: ' + (data.error || 'sem descrição'));
  if (!findMatchingShow(data, title)) {
    throw new Error('A busca por "' + title + '" retornou outra série. Importação cancelada.');
  }
  return Array.isArray(data.subtitles) ? data.subtitles : [];
}

async function downloadPackage(subtitle, destination) {
  const url = new URL(subtitle.url, 'https://dl.subdl.com');
  if (url.hostname !== 'dl.subdl.com') throw new Error('Host de download inesperado: ' + url.hostname);
  consumeBudget('downloads');
  const response = await fetch(url, { signal: AbortSignal.timeout(120000) });
  if (response.status === 429 || response.status === 503) {
    const retryAfter = response.headers.get('retry-after');
    throw new Error('Download SUBDL HTTP ' + response.status +
      (retryAfter ? '; Retry-After: ' + retryAfter : '') + '. Fila interrompida.');
  }
  if (!response.ok) throw new Error('Download SUBDL respondeu HTTP ' + response.status);
  const bytes = Buffer.from(await response.arrayBuffer());
  if (bytes.length < 4 || bytes[0] !== 0x50 || bytes[1] !== 0x4b) {
    throw new Error('O conteúdo baixado não é um ZIP válido.');
  }
  const temporary = destination + '.part';
  fs.writeFileSync(temporary, bytes, { mode: 0o600 });
  const test = spawnSync('unzip', ['-tqq', temporary], { encoding: 'utf8' });
  if (test.status !== 0) {
    fs.rmSync(temporary, { force: true });
    throw new Error('ZIP falhou na validação: ' + (test.stderr || test.stdout || 'erro desconhecido'));
  }
  fs.renameSync(temporary, destination);
}

function importSeason(slug, season, subtitle, archive, mappingFile) {
  const isLocal = String(subtitle.url || '').startsWith('/local/');
  const safePath = isLocal ? '' : new URL(subtitle.url, 'https://dl.subdl.com').pathname;
  const sourceUrl = isLocal ? 'https://subdl.com' : 'https://dl.subdl.com' + safePath;
  const providerPrefix = isLocal ? 'subdl:' + slug + ':season:' + season : 'subdl:' + safePath;
  const result = spawnSync('php', [
    importer, slug, String(season), 'subdl.com', providerPrefix,
    archive, sourceUrl, mappingFile
  ], { cwd: corpusRoot, encoding: 'utf8' });
  if (result.stdout) process.stdout.write(result.stdout);
  if (result.stderr) process.stderr.write(result.stderr);
  if (result.error) throw result.error;
  if (result.status !== 0) throw new Error('Importador terminou com código ' + result.status);
}

function getPendingSeasons(inventory) {
  const bySlug = new Map();
  for (const row of inventory) {
    if (!bySlug.has(row.slug)) bySlug.set(row.slug, []);
    bySlug.get(row.slug).push({
      season: Number(row.season),
      total: Number(row.episode_count),
      covered: Number(row.covered_count)
    });
  }
  const pending = [];
  for (const slug of seriesOrder) {
    const firstSeason = slug === 'the-simpsons' ? 6 : 1;
    for (const item of bySlug.get(slug) || []) {
      if (item.season >= firstSeason && item.covered < item.total) {
        pending.push({ slug, season: item.season });
      }
    }
  }
  return pending;
}

async function main() {
  if (!fs.existsSync(keyFile)) throw new Error('Chave SUBDL não encontrada em ' + keyFile);
  const apiKey = fs.readFileSync(keyFile, 'utf8').trim();
  if (!apiKey || /\s/.test(apiKey)) throw new Error('api-key-free.txt deve conter somente a chave em uma linha.');

  const inventory = getSeasonInventory();
  const pending = getPendingSeasons(inventory);
  console.log('SUBDL: ' + pending.length + ' temporadas pendentes; início em The Simpsons S06.');
  console.log('Limites locais: 2000 consultas/dia, 250 downloads/dia; pausa de 10 segundos por temporada.');

  if (process.argv.includes('--dry-run')) {
    for (const item of pending) console.log(item.slug + ' S' + String(item.season).padStart(2, '0'));
    return;
  }
  const maxArg = process.argv.find(value => value.startsWith('--max-seasons='));
  const maxSeasons = maxArg ? Number(maxArg.split('=')[1]) : pending.length;
  if (!Number.isInteger(maxSeasons) || maxSeasons < 1) throw new Error('--max-seasons deve ser um inteiro positivo.');
  const queue = pending.slice(0, maxSeasons);

  for (let index = 0; index < queue.length; index++) {
    const item = queue[index];
    const row = inventory.find(value => value.slug === item.slug && Number(value.season) === item.season);
    const title = searchTitles[item.slug] || row.name;
    const seasonLabel = String(item.season).padStart(2, '0');
    const seasonDir = path.join(downloadRoot, item.slug, 'season-' + seasonLabel);
    const archive = path.join(seasonDir, 'subdl-season-' + seasonLabel + '.zip');
    const mappingFile = path.join(seasonDir, 'unpack-files.json');
    const metaFile = path.join(seasonDir, 'subdl-meta.json');
    fs.mkdirSync(seasonDir, { recursive: true });

    console.log('\n[' + (index + 1) + '/' + queue.length + '] ' + row.name + ' — temporada ' + item.season);
    let subtitle = null;

    if (fs.existsSync(archive)) {
      console.log('Pacote local existente; reutilizando sem nova consulta.');
      subtitle = fs.existsSync(metaFile) ? JSON.parse(fs.readFileSync(metaFile, 'utf8')) :
        { url: '/local/' + path.basename(archive), unpack_files: [] };
    } else {
      const results = await searchSeason(apiKey, title, item.season);
      subtitle = results.find(value => value.full_season === true && value.url) || null;
      if (!subtitle) {
        console.log('Nenhum pacote de temporada completa em inglês; seguindo sem insistir.');
      } else {
        const safeMapping = (subtitle.unpack_files || []).map(file => ({
          name: file.name, season: file.season, episode: file.episode
        })).filter(file => file.name && Number.isInteger(Number(file.episode)) && Number(file.episode) > 0);
        fs.writeFileSync(mappingFile, JSON.stringify(safeMapping, null, 2) + '\n');
        const safePath = new URL(subtitle.url, 'https://dl.subdl.com').pathname;
        fs.writeFileSync(metaFile, JSON.stringify({ url: safePath, name: subtitle.name }) + '\n');
        await downloadPackage(subtitle, archive);
        console.log('Pacote salvo: ' + path.relative(projectRoot, archive) +
          ' (' + fs.statSync(archive).size + ' bytes).');
      }
    }

    if (subtitle && fs.existsSync(archive)) {
      if (!fs.existsSync(mappingFile)) fs.writeFileSync(mappingFile, '[]\n');
      importSeason(item.slug, item.season, subtitle, archive, mappingFile);
    }

    if (index < queue.length - 1) {
      console.log('Pausa de 10 segundos antes da próxima temporada.');
      await sleep(SEASON_DELAY_MS);
    }
  }

  const usage = readUsage();
  console.log('\nFILA SUBDL CONCLUÍDA. Uso UTC ' + usage.date + ': ' +
    usage.requests + '/' + DAILY_REQUEST_LIMIT + ' consultas, ' +
    usage.downloads + '/' + DAILY_DOWNLOAD_LIMIT + ' downloads.');
}

main().catch(error => {
  console.error('\nFILA SUBDL INTERROMPIDA:', error.message);
  process.exitCode = 1;
});

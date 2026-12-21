const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const crypto = require('node:crypto');

const [slug, urlTemplate, firstArg, lastArg] = process.argv.slice(2);
const first = Number(firstArg);
const last = Number(lastArg);
if (!slug || !urlTemplate || !Number.isInteger(first) || !Number.isInteger(last) || first < 0 || last < first || !urlTemplate.includes('{season}')) {
  console.error('Uso: node src/download-series.js <series-slug> <url-com-{season}> <primeira-temporada> <ultima-temporada>');
  process.exit(2);
}

const root = path.resolve(__dirname, '../..');
const downloadScript = path.join(__dirname, 'download-season.js');
const importer = path.join(root, 'import-season-archive.php');
const providerSeriesId = process.env.TV_SUBTITLES_SERIES_ID;
if (!providerSeriesId) throw new Error('Defina TV_SUBTITLES_SERIES_ID para identificar a série no provedor.');
const outputBase = path.join(root, 'downloads', slug);

function wait(ms) {
  return new Promise(resolve => setTimeout(resolve, ms));
}
function randomPause() {
  const minutes = 1 + Math.floor(Math.random() * 2);
  const seconds = 1 + Math.floor(Math.random() * 59);
  const totalSeconds = minutes * 60 + seconds;
  return { seconds: totalSeconds, milliseconds: totalSeconds * 1000 };
}
function run(command, args) {
  const result = spawnSync(command, args, { encoding: 'utf8', stdio: 'inherit' });
  if (result.error) throw result.error;
  if (result.status === 4) return 4;
  if (result.status !== 0) {
    const error = new Error(command + ' terminou com código ' + result.status);
    error.exitCode = result.status || 1;
    throw error;
  }
}
function findArchive(dir) {
  if (!fs.existsSync(dir)) return null;
  return fs.readdirSync(dir).filter(name => name.toLowerCase().endsWith('.zip'))
    .map(name => path.join(dir, name))
    .find(file => fs.statSync(file).isFile()) || null;
}

(async () => {
  for (let season = first; season <= last; season++) {
    const seasonDir = path.join(outputBase, 'season-' + String(season).padStart(2, '0'));
    fs.mkdirSync(seasonDir, { recursive: true });
    try {
      let archive = findArchive(seasonDir);
      let contactedProvider = false;

      if (archive) {
        console.log('Temporada ' + season + ': pacote local existente; sem nova visita ao provedor.');
      } else {
        const url = urlTemplate.replaceAll('{season}', String(season));
        contactedProvider = true;
        console.log('Temporada ' + season + ': iniciando visita única a ' + url);
        const downloadResult = run(process.execPath, [downloadScript, url, seasonDir]);
        if (downloadResult === 4) {
          console.log('Temporada ' + season + ': nenhum pacote inglês disponível; ignorando.');
          if (season < last) {
            const pause = randomPause();
            console.log('Aguardando ' + pause.seconds + ' segundos antes da próxima temporada.');
            await wait(pause.milliseconds);
          }
          continue;
        }
        archive = findArchive(seasonDir);
        if (!archive) throw new Error('Download terminou sem produzir um ZIP reconhecido.');
      }

      console.log('Importando temporada ' + season + ' no catálogo...');
      const sourceUrl = urlTemplate.replaceAll('{season}', String(season));
      run('php', [importer, slug, String(season), providerSeriesId, archive, sourceUrl]);

      if (season < last && contactedProvider) {
        const pause = randomPause();
        console.log('Aguardando ' + pause.seconds + ' segundos antes da próxima temporada.');
        await wait(pause.milliseconds);
      }
    } catch (error) {
      if (error.exitCode === 3) {
        console.error('LIMITE/INDISPONIBILIDADE DO PROVEDOR na temporada ' + season + '; interrompendo para não insistir.');
        throw error;
      }
      console.error('TEMPORADA ' + season + ' IGNORADA: ' + error.message);
      if (season < last) {
        const pause = randomPause();
        console.log('Aguardando ' + pause.seconds + ' segundos antes da próxima temporada.');
        await wait(pause.milliseconds);
      }
    }
  }
  console.log('SÉRIE CONCLUÍDA');
})().catch(error => {
  console.error('PROCESSO INTERROMPIDO:', error.message);
  process.exit(error.exitCode || 1);
});

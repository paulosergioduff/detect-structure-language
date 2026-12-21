const { spawnSync } = require('node:child_process');
const crypto = require('node:crypto');

// IDs confirmados em páginas de séries/temporadas do TVSubtitles.
const series = [
  { slug: 'friends', id: 65, seasons: 10 },
  { slug: 'the-simpsons', id: 32, seasons: 38 },
  { slug: 'seinfeld', id: 89, seasons: 9 },
  { slug: 'the-big-bang-theory', id: 154, seasons: 12 },
  { slug: 'cheers', id: 2542, seasons: 11 },
  { slug: 'frasier', id: 539, seasons: 11 },
  { slug: 'modern-family', id: 510, seasons: 11 },
  { slug: 'everybody-loves-raymond', id: 86, seasons: 9 },
  { slug: 'two-and-a-half-men', id: 56, seasons: 12 },
  { slug: 'the-cosby-show', id: 1451, seasons: 8 },
  { slug: 'that-70s-show', id: 633, seasons: 8 },
  { slug: 'the-office-us', id: 58, seasons: 9 },
  { slug: 'parks-and-recreation', id: 412, seasons: 7 },
  { slug: 'how-i-met-your-mother', id: 110, seasons: 9 }
];
const root = require('node:path').resolve(__dirname, '../..');
const runner = require('node:path').join(__dirname, 'download-series.js');
const pause = () => ({ seconds: 10, ms: 10_000 });
const requestedStart = process.argv[2];
const startIndex = requestedStart ? series.findIndex(item => item.slug === requestedStart) : 0;
if (startIndex < 0) throw new Error('Série inicial não encontrada: ' + requestedStart);
const queue = series.slice(startIndex);
const wait = ms => new Promise(resolve => setTimeout(resolve, ms));

(async () => {
  console.log('FILA DO CATÁLOGO: ' + queue.length + ' séries a partir de ' + queue[0].slug + '.');
  console.log('Não mapeadas: Home Improvement e I Love Lucy (ID de provedor ainda não confirmado).');
  for (let i = 0; i < queue.length; i++) {
    const item = queue[i];
    console.log('\n=== SÉRIE ' + (startIndex + i + 1) + '/' + series.length + ': ' + item.slug + ' ===');
    const result = spawnSync(process.execPath, [runner, item.slug,
      'https://www.tvsubtitles.net/subtitle-' + item.id + '-{season}-en.html', '1', String(item.seasons)], {
      cwd: root,
      env: { ...process.env, TV_SUBTITLES_SERIES_ID: String(item.id) },
      stdio: 'inherit'
    });
    if (result.error) throw result.error;
    if (result.status !== 0) {
      console.error('FILA INTERROMPIDA em ' + item.slug + ', código ' + result.status + '.');
      process.exit(result.status || 1);
    }
    if (i < queue.length - 1) {
      const p = pause();
      console.log('Intervalo entre séries: ' + p.seconds + ' segundos.');
      await wait(p.ms);
    }
  }
  console.log('\nFILA CONCLUÍDA.');
})().catch(error => { console.error('FILA INTERROMPIDA:', error.message); process.exit(1); });

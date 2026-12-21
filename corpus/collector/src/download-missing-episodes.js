const fs = require('node:fs');
const path = require('node:path');
const { execFileSync, spawnSync } = require('node:child_process');
const corpusRoot = path.resolve(__dirname, '../..');
const projectRoot = path.resolve(corpusRoot, '..');
const keyFile = path.resolve(projectRoot, '../api-key-free.txt');
const ledgerFile = path.join(corpusRoot, 'collector', 'episode-download-ledger.json');
const downloadRoot = path.join(corpusRoot, 'downloads-subdl-episodes');
const importer = path.join(corpusRoot, 'import-season-archive.php');
const DELAY_MS = 10000, DAILY_REQUEST_LIMIT = 2000, DAILY_DOWNLOAD_LIMIT = 250;
const usageFile = path.join(corpusRoot, 'collector', 'subdl-usage.json');
const sleep = ms => new Promise(resolve => setTimeout(resolve, ms));
function readJson(file, fallback) {
  if (!fs.existsSync(file)) return fallback;
  try { return JSON.parse(fs.readFileSync(file, 'utf8')); }
  catch { throw new Error('JSON inválido: ' + file + '. Não será sobrescrito.'); }
}
function atomicJson(file, value) {
  const temp = file + '.tmp';
  fs.writeFileSync(temp, JSON.stringify(value, null, 2) + '\n', { mode: 0o600 });
  fs.renameSync(temp, file);
}
function getUsage() {
  const today = new Date().toISOString().slice(0, 10), old = readJson(usageFile, {});
  return old.date === today ? old : { date: today, requests: 0, downloads: 0 };
}
function consume(kind) {
  const usage = getUsage(), limit = kind === 'requests' ? DAILY_REQUEST_LIMIT : DAILY_DOWNLOAD_LIMIT;
  if ((usage[kind] || 0) >= limit) throw new Error('Limite SUBDL atingido: ' + kind + ' ' + usage[kind] + '/' + limit);
  usage[kind] = (usage[kind] || 0) + 1; atomicJson(usageFile, usage);
}
function getPendingEpisodes() {
  const php = "require 'config.php'; $db=corpus_db(); " +
    "$sql=\"SELECT s.slug,s.name,e.id AS episode_id,e.season,e.episode_number,e.title,e.episode_code FROM episodes e JOIN series s ON s.id=e.series_id WHERE e.season>0 AND NOT EXISTS (SELECT 1 FROM episode_subtitle_assets a WHERE a.episode_id=e.id) ORDER BY s.id,e.season,e.episode_number\"; " +
    "echo json_encode($db->query($sql)->fetchAll(PDO::FETCH_ASSOC), JSON_UNESCAPED_UNICODE);";
  return JSON.parse(execFileSync('php', ['-r', php], { cwd: corpusRoot, encoding: 'utf8' }));
}
const episodeKey = x => x.slug + ':S' + x.season + ':E' + x.episode_number;
const safeSlug = x => String(x).replace(/[^a-z0-9-]/gi, '-');
const isSubtitle = x => /\.(srt|ass|ssa|sub|vtt)$/i.test(x);
async function requestJson(url, ledger, key) {
  if (ledger.requests[key]) return { skipped: true };
  consume('requests');
  ledger.requests[key] = { state: 'reserved', at: new Date().toISOString() }; atomicJson(ledgerFile, ledger);
  const response = await fetch(url, { headers: { Accept: 'application/json' }, signal: AbortSignal.timeout(45000) });
  ledger.requests[key] = { state: 'responded', http_status: response.status, at: new Date().toISOString() };
  atomicJson(ledgerFile, ledger);
  if (response.status === 429 || response.status === 503) throw new Error('SUBDL HTTP ' + response.status + '; fila interrompida sem retry.');
  if (!response.ok) throw new Error('SUBDL HTTP ' + response.status + '; requisição registrada e não será repetida.');
  const data = await response.json();
  if (data.status === false) throw new Error('SUBDL: ' + (data.error || 'resposta de erro'));
  return { data };
}
async function downloadOnce(url, destination, ledger, key) {
  if (ledger.requests[key]) return false;
  consume('downloads');
  ledger.requests[key] = { state: 'reserved', at: new Date().toISOString() }; atomicJson(ledgerFile, ledger);
  const response = await fetch(url, { signal: AbortSignal.timeout(120000) });
  ledger.requests[key] = { state: 'responded', http_status: response.status, at: new Date().toISOString() };
  atomicJson(ledgerFile, ledger);
  if (response.status === 429 || response.status === 503) throw new Error('Download SUBDL HTTP ' + response.status + '; fila interrompida sem retry.');
  if (!response.ok) throw new Error('Download SUBDL HTTP ' + response.status + '; não será repetido.');
  const bytes = Buffer.from(await response.arrayBuffer());
  if (!bytes.length) throw new Error('Download vazio; não será repetido.');
  fs.mkdirSync(path.dirname(destination), { recursive: true }); fs.writeFileSync(destination, bytes, { mode: 0o600 });
  return true;
}
function importEpisode(item, archive, mapping, sourceUrl, prefix) {
  const r = spawnSync('php', [importer,item.slug,String(item.season),'subdl.com',prefix,archive,sourceUrl,mapping], { cwd: corpusRoot, encoding: 'utf8' });
  if (r.stdout) process.stdout.write(r.stdout); if (r.stderr) process.stderr.write(r.stderr);
  if (r.error) throw r.error; if (r.status !== 0) throw new Error('Importador terminou com código ' + r.status);
}
async function main() {
  if (!fs.existsSync(keyFile)) throw new Error('Chave SUBDL não encontrada: ' + keyFile);
  const apiKey = fs.readFileSync(keyFile, 'utf8').trim();
  if (!apiKey || /\s/.test(apiKey)) throw new Error('Chave SUBDL inválida.');
  const ledger = readJson(ledgerFile, { version: 1, requests: {} });
  const pending = getPendingEpisodes();
  const queue = pending.filter(x => !ledger.requests['search:' + episodeKey(x)]);
  console.log('Episódios sem legenda no banco: ' + pending.length);
  console.log('Buscas individuais ainda não tentadas: ' + queue.length);
  console.log('Pausa entre requisições HTTP: 10 segundos; sem retry.');
  if (process.argv.includes('--dry-run')) { for (const x of queue) console.log(x.episode_code + ' — ' + x.title); return; }
  for (let i=0; i<queue.length; i++) {
    const item=queue[i], ek=episodeKey(item), sk='search:'+ek, label=item.episode_code||ek;
    console.log('\n['+(i+1)+'/'+queue.length+'] '+label+' — '+item.title);
    try {
      const params=new URLSearchParams({api_key:apiKey,film_name:item.name,type:'tv',season_number:String(item.season),episode_number:String(item.episode_number),languages:'EN',unpack:'1',subs_per_page:'30'});
      const result=await requestJson('https://api.subdl.com/api/v1/subtitles?'+params,ledger,sk);
      if (!result.data) { console.log('Busca já registrada; ignorando.'); continue; }
      const results=Array.isArray(result.data.subtitles)?result.data.subtitles:[];
      const match=results.find(v=>v.full_season!==true && Number(v.season??v.season_number??item.season)===Number(item.season) && Number(v.episode??v.episode_number??item.episode_number)===Number(item.episode_number) && v.url);
      if (!match) {
        ledger.requests[sk].state='no_result'; atomicJson(ledgerFile,ledger);
        console.log('Nenhuma legenda individual correspondente; sem retry.');
      } else {
        const url=new URL(match.url,'https://dl.subdl.com');
        if(url.hostname!=='dl.subdl.com') throw new Error('Host de download inesperado: '+url.hostname);
        const dk='download:'+ek+':'+url.pathname;
        const dir=path.join(downloadRoot,safeSlug(item.slug),'season-'+String(item.season).padStart(2,'0'));
        const ext=path.extname(url.pathname)||'.zip';
        const raw=path.join(dir,'episode-'+String(item.episode_number).padStart(2,'0')+ext);
        const archive=path.join(dir,'episode-'+String(item.episode_number).padStart(2,'0')+'.zip');
        const mapping=path.join(dir,'episode-'+String(item.episode_number).padStart(2,'0')+'.mapping.json');
        await sleep(DELAY_MS);
        const downloaded=await downloadOnce(url.href,raw,ledger,dk);
        if (!downloaded && !fs.existsSync(raw) && !fs.existsSync(archive)) {
          console.log('Download já registrado; ignorando sem repetir.');
        } else {
          let importFile=raw;
          if(raw.toLowerCase().endsWith('.zip')) {
            const names=execFileSync('unzip',['-Z1',raw],{encoding:'utf8'}).split(/\r?\n/).filter(isSubtitle);
            if(!names.length) throw new Error('ZIP sem arquivos de legenda.');
            fs.writeFileSync(mapping,JSON.stringify(names.map(name=>({name:path.basename(name),season:Number(item.season),episode:Number(item.episode_number)})),null,2)+'\n');
          } else if(isSubtitle(raw)) {
            const ext2=path.extname(raw), stage=path.join(dir,'staging-'+item.episode_number);
            fs.mkdirSync(stage,{recursive:true});
            const staged=path.join(stage,'S'+String(item.season).padStart(2,'0')+'E'+String(item.episode_number).padStart(2,'0')+ext2);
            fs.copyFileSync(raw,staged);
            const zipped=spawnSync('zip',['-q','-j',archive,staged]);
            fs.rmSync(stage,{recursive:true,force:true});
            if(zipped.status!==0) throw new Error('Falha ao empacotar legenda individual.');
            importFile=archive; fs.writeFileSync(mapping,'[]\n');
          } else throw new Error('Formato individual não reconhecido: '+raw);
          importEpisode(item,importFile,mapping,url.href,'subdl:episode:'+ek+':'+url.pathname);
          ledger.requests[sk].state='imported'; atomicJson(ledgerFile,ledger);
        }
      }
    } catch(e) {
      console.error('EPISÓDIO IGNORADO: '+e.message);
      if(/HTTP 429|HTTP 503/.test(e.message)) throw e;
    }
    if(i<queue.length-1) await sleep(DELAY_MS);
  }
  console.log('\nPROCESSAMENTO INDIVIDUAL CONCLUÍDO.');
}
main().catch(e=>{console.error('\nFILA INDIVIDUAL INTERROMPIDA:',e.message);process.exitCode=1;});

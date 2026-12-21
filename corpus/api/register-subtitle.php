<?php
declare(strict_types=1);
require dirname(__DIR__).'/config.php';
if($_SERVER['REQUEST_METHOD']!=='POST')corpus_json(['error'=>'Use POST com JSON.'],405);
$expected=getenv('CORPUS_INGEST_TOKEN')?:'';$provided=$_SERVER['HTTP_X_CORPUS_TOKEN']??'';
if($expected===''||!hash_equals($expected,$provided))corpus_json(['error'=>'Ingestão não autorizada. Configure CORPUS_INGEST_TOKEN.'],401);
$data=json_decode(file_get_contents('php://input')?:'',true);
if(!is_array($data))corpus_json(['error'=>'JSON inválido.'],400);
$slug=trim((string)($data['series_slug']??''));$filename=trim((string)($data['filename']??''));
if($slug===''||$filename==='')corpus_json(['error'=>'series_slug e filename são obrigatórios.'],422);
$db=corpus_db();$q=$db->prepare('SELECT id,name FROM series WHERE slug=?');$q->execute([$slug]);$series=$q->fetch();
if(!$series)corpus_json(['error'=>'Série não cadastrada: '.$slug],404);
$q=$db->prepare('INSERT OR IGNORE INTO subtitles(series_id,title,season,episode,filename,local_path,source_url,source_name) VALUES(:series_id,:title,:season,:episode,:filename,:local_path,:source_url,:source_name)');
$q->execute([
 ':series_id'=>$series['id'],':title'=>isset($data['title'])?trim((string)$data['title']):null,
 ':season'=>isset($data['season'])&&$data['season']!==''?max(0,(int)$data['season']):null,
 ':episode'=>isset($data['episode'])&&$data['episode']!==''?max(0,(int)$data['episode']):null,
 ':filename'=>$filename,':local_path'=>isset($data['local_path'])?trim((string)$data['local_path']):null,
 ':source_url'=>isset($data['source_url'])?trim((string)$data['source_url']):null,
 ':source_name'=>isset($data['source_name'])?trim((string)$data['source_name']):null
]);
corpus_json(['ok'=>true,'inserted'=>$q->rowCount()===1,'series'=>$series['name'],'filename'=>$filename]);

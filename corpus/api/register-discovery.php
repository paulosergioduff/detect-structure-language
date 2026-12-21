<?php
declare(strict_types=1);
require dirname(__DIR__).'/config.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') corpus_json(['error'=>'Use POST com JSON.'],405);
$expected = getenv('CORPUS_INGEST_TOKEN') ?: '';
$provided = $_SERVER['HTTP_X_CORPUS_TOKEN'] ?? '';
if ($expected === '' || !hash_equals($expected,$provided)) corpus_json(['error'=>'Ingestão não autorizada. Configure CORPUS_INGEST_TOKEN.'],401);
$data = json_decode(file_get_contents('php://input') ?: '', true);
if (!is_array($data)) corpus_json(['error'=>'JSON inválido.'],400);

$episodeCode = strtoupper(trim((string)($data['episode_code'] ?? '')));
$slug = trim((string)($data['series_slug'] ?? ''));
$provider = trim((string)($data['provider'] ?? ''));
$resultId = trim((string)($data['provider_result_id'] ?? ''));
$season = filter_var($data['season'] ?? null,FILTER_VALIDATE_INT);
$number = filter_var($data['episode_number'] ?? null,FILTER_VALIDATE_INT);
$language = strtolower(trim((string)($data['language'] ?? 'en')));
if ($provider==='' || $resultId==='' || ($episodeCode==='' && ($slug==='' || $season===false || $number===false))) {
    corpus_json(['error'=>'Informe episode_code ou series_slug + season + episode_number, além de provider e provider_result_id.'],422);
}
if ($season!==false && $season!==null && $season<0 || $number!==false && $number!==null && $number<0 || !preg_match('/^[a-z]{2,3}$/',$language)) {
    corpus_json(['error'=>'Temporada, episódio ou idioma inválido.'],422);
}

$db=corpus_db();
if($episodeCode!==''){
    $q=$db->prepare('SELECT e.id,e.title,e.episode_code,s.name,s.slug,s.series_code,e.season,e.episode_number
        FROM episodes e JOIN series s ON s.id=e.series_id WHERE e.episode_code=?');
    $q->execute([$episodeCode]);$episode=$q->fetch();
    if(!$episode) corpus_json(['error'=>'Código de episódio não encontrado.'],404);
    if($slug!=='' && $episode['slug']!==$slug) corpus_json(['error'=>'O código do episódio não pertence à série informada.'],409);
}else{
    $q=$db->prepare('SELECT e.id,e.title,e.episode_code,s.name,s.slug,s.series_code,e.season,e.episode_number
        FROM episodes e JOIN series s ON s.id=e.series_id
        WHERE s.slug=? AND e.season=? AND e.episode_number=?');
    $q->execute([$slug,$season,$number]);$matches=$q->fetchAll();
    if(count($matches)===0) corpus_json(['error'=>'Episódio não encontrado no catálogo.'],404);
    if(count($matches)>1) corpus_json(['error'=>'Correspondência ambígua; não associe automaticamente.'],409);
    $episode=$matches[0];
}
$existing=$db->prepare('SELECT episode_id FROM subtitle_discoveries WHERE provider=? AND provider_result_id=?');
$existing->execute([$provider,$resultId]);$previous=$existing->fetchColumn();
if($previous!==false && (int)$previous!==(int)$episode['id']) {
    corpus_json(['error'=>'Este identificador do provedor já está associado a outro episódio.','provider_result_id'=>$resultId],409);
}
$insert=$db->prepare("INSERT OR IGNORE INTO subtitle_discoveries
    (episode_id,provider,provider_result_id,language,release_name,filename,format,source_url)
    VALUES (?,?,?,?,?,?,?,?)");
$insert->execute([
    $episode['id'],$provider,$resultId,$language,
    isset($data['release_name'])?trim((string)$data['release_name']):null,
    isset($data['filename'])?trim((string)$data['filename']):null,
    isset($data['format'])?strtolower(trim((string)$data['format'])):null,
    isset($data['source_url'])?trim((string)$data['source_url']):null
]);
corpus_json([
    'ok'=>true,'inserted'=>$insert->rowCount()===1,'series'=>$episode['name'],
    'series_code'=>$episode['series_code'],'episode_code'=>$episode['episode_code'],
    'season'=>(int)$episode['season'],'episode_number'=>(int)$episode['episode_number'],
    'episode_title'=>$episode['title'],'provider'=>$provider,
    'provider_result_id'=>$resultId,'downloaded'=>false
]);

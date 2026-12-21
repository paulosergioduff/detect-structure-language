<?php
declare(strict_types=1);
require __DIR__.'/config.php';

if ($argc !== 6 && $argc !== 8) {
    fwrite(STDERR,"Uso legado: php import-season-archive.php <series-slug> <season> <provider-series-id> <arquivo.zip> <source-url>\n");
    fwrite(STDERR,"Uso genérico: php import-season-archive.php <series-slug> <season> <provider> <provider-prefix> <arquivo.zip> <source-url> <mapping.json>\n");
    exit(2);
}
if ($argc === 6) {
    [$script,$slugArg,$seasonArg,$providerSeriesId,$archive,$sourceUrl] = $argv;
    $provider = 'tvsubtitles.net';
    $providerPrefix = 'tvsubtitles:'.$providerSeriesId.'-'.$seasonArg.'-en';
    $mappingPath = null;
} else {
    [$script,$slugArg,$seasonArg,$provider,$providerPrefix,$archive,$sourceUrl,$mappingPath] = $argv;
}
$season = filter_var($seasonArg,FILTER_VALIDATE_INT);
if ($season === false || $season < 0 || !is_file($archive)) {
    fwrite(STDERR,"Temporada ou arquivo inválido.\n"); exit(2);
}
if (!class_exists(ZipArchive::class)) {
    fwrite(STDERR,"A extensão PHP ZipArchive não está instalada.\n"); exit(2);
}
$db=corpus_db();
$q=$db->prepare('SELECT id,name,series_code FROM series WHERE slug=?');
$q->execute([$slugArg]);$series=$q->fetch();
if(!$series){fwrite(STDERR,"Série não encontrada: {$slugArg}\n");exit(2);}

$zip=new ZipArchive();
if($zip->open($archive)!==true){fwrite(STDERR,"Não foi possível abrir o ZIP.\n");exit(2);}
$episodeMap=[];
if ($mappingPath !== null && is_file($mappingPath)) {
    $mapping=json_decode((string)file_get_contents($mappingPath),true);
    if (is_array($mapping)) {
        foreach ($mapping as $item) {
            if (!empty($item['name']) && isset($item['episode'])) {
                $episodeMap[strtolower(basename((string)$item['name']))]=$item;
            }
        }
    }
}
$targetDir=__DIR__.'/downloads/'.$slugArg.'/season-'.sprintf('%02d',$season).'/files';
if(!is_dir($targetDir) && !mkdir($targetDir,0775,true) && !is_dir($targetDir)) throw new RuntimeException('Falha ao criar diretório de saída.');
$findEpisode=$db->prepare('SELECT id,episode_code,title FROM episodes WHERE series_id=? AND season=? AND episode_number=?');
$findAsset=$db->prepare('SELECT id,local_path FROM subtitle_assets WHERE sha256=?');
$insertAsset=$db->prepare('INSERT OR IGNORE INTO subtitle_assets(sha256,language,format,original_filename,local_path,file_size) VALUES(?,?,?,?,?,?)');
$linkAsset=$db->prepare('INSERT OR IGNORE INTO episode_subtitle_assets(episode_id,asset_id) VALUES(?,?)');
$upsertDiscovery=$db->prepare("INSERT INTO subtitle_discoveries
    (episode_id,provider,provider_result_id,language,release_name,filename,format,source_url,asset_id)
    VALUES (?,?,?,?,?,?,?,?,?)
    ON CONFLICT(provider,provider_result_id) DO UPDATE SET asset_id=excluded.asset_id");
$imported=0;$duplicates=0;$unmatched=[];$seenHashes=[];
for($i=0;$i<$zip->numFiles;$i++){
    $entry=$zip->getNameIndex($i);
    if($entry===false || str_ends_with($entry,'/')) continue;
    $filename=basename(str_replace('\\','/',$entry));
    $ext=strtolower(pathinfo($filename,PATHINFO_EXTENSION));
    if(!in_array($ext,['srt','ass','ssa','sub','vtt'],true)) continue;
    $mapped=$episodeMap[strtolower($filename)]??null;
    if (preg_match('/(?:^|[^0-9])S(\d{1,2})E(\d{1,2})(?:[^0-9]|$)/i',$filename,$m)) {
        $fileSeason=(int)$m[1];$episodeNumber=(int)$m[2];
    } elseif (preg_match('/(?:^|[^0-9])(\d{1,2})x(\d{1,2})(?:[^0-9]|$)/i',$filename,$m)) {
        $fileSeason=(int)$m[1];$episodeNumber=(int)$m[2];
    } elseif ($provider === 'subdl.com' && preg_match('/^\s*(\d{1,2})\s+.+\.(?:srt|ass|ssa|sub|vtt)$/i',$filename,$m)) {
        $fileSeason=$season;$episodeNumber=(int)$m[1];
    } elseif ($mapped !== null && (int)($mapped['season']??0) === $season && (int)($mapped['episode']??0) > 0) {
        $fileSeason=$season;$episodeNumber=(int)$mapped['episode'];
    } else {
        $unmatched[]=$filename;continue;
    }
    if ($episodeNumber < 1) {$unmatched[]=$filename;continue;}
    if($fileSeason!==$season){$unmatched[]=$filename;continue;}
    $findEpisode->execute([$series['id'],$fileSeason,$episodeNumber]);
    $matches=$findEpisode->fetchAll();
    if(count($matches)!==1){$unmatched[]=$filename;continue;}
    $bytes=$zip->getFromIndex($i);
    if($bytes===false) throw new RuntimeException("Falha ao ler {$filename} do ZIP.");
    $sha=hash('sha256',$bytes);$size=strlen($bytes);
    $findAsset->execute([$sha]);$asset=$findAsset->fetch();
    if($asset){
        $assetId=(int)$asset['id'];$duplicates++;
    }else{
        $safe=preg_replace('/[^A-Za-z0-9._-]+/','_',$filename);
        $destination=$targetDir.'/'.$safe;
        if(is_file($destination)) $destination=$targetDir.'/'.pathinfo($safe,PATHINFO_FILENAME).'-'.substr($sha,0,10).'.'.$ext;
        if(file_put_contents($destination,$bytes)===false) throw new RuntimeException("Falha ao salvar {$filename}.");
        $relative=str_replace(dirname(__DIR__).'/','', $destination);
        $insertAsset->execute([$sha,'en',$ext,$filename,$relative,$size]);
        $findAsset->execute([$sha]);$asset=$findAsset->fetch();$assetId=(int)$asset['id'];
    }
    $linkAsset->execute([(int)$matches[0]['id'],$assetId]);
    $providerId=$providerPrefix.':'.$filename;
    $upsertDiscovery->execute([
        (int)$matches[0]['id'],$provider,$providerId,'en',
        pathinfo($filename,PATHINFO_FILENAME),$filename,$ext,
        $sourceUrl,$assetId
    ]);
    $imported++;
    $seenHashes[$sha]=true;
}
$zip->close();
echo "Série: {$series['name']} ({$series['series_code']})\n";
echo "Temporada: {$season}\n";
echo "Arquivos associados a episódios: {$imported}\n";
echo "Arquivos cujo conteúdo já existia (SHA-256): {$duplicates}\n";
echo "Conteúdos únicos nesta importação: ".count($seenHashes)."\n";
echo "Arquivos sem associação automática: ".count($unmatched)."\n";
foreach($unmatched as $name) echo "  SEM MATCH: {$name}\n";

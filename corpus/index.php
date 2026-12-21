<?php
declare(strict_types=1);
require __DIR__.'/config.php';
$db=corpus_db();
$series=$db->query("SELECT s.*,
    COUNT(DISTINCT e.id) AS episode_count,
    COUNT(DISTINCT d.episode_id) AS covered_count
    FROM series s
    LEFT JOIN episodes e ON e.series_id=s.id
    LEFT JOIN subtitle_discoveries d ON d.episode_id=e.id AND d.language='en'
    GROUP BY s.id
    ORDER BY CASE WHEN s.commercial_rank IS NULL THEN 1 ELSE 0 END,s.commercial_rank,s.name")->fetchAll();
$totalEpisodes=array_sum(array_column($series,'episode_count'));
$coveredEpisodes=array_sum(array_column($series,'covered_count'));
$coverage=$totalEpisodes?($coveredEpisodes/$totalEpisodes*100):0;
$uncovered=max(0,$totalEpisodes-$coveredEpisodes);
$colors=['#2563eb','#0f766e','#d97706','#7c3aed','#db2777','#0891b2','#65a30d','#ea580c','#4f46e5','#be123c','#0d9488','#9333ea','#ca8a04','#0284c7','#c026d3','#64748b'];
$segments=[];$ci=0;
foreach($series as $s){$n=(int)$s['covered_count'];if($n>0)$segments[]=['name'=>$s['name'],'count'=>$n,'pct'=>$totalEpisodes?$n/$totalEpisodes*100:0,'color'=>$colors[$ci%count($colors)]];$ci++;}
$parts=[];$angle=0.0;
foreach($segments as $seg){$next=$angle+$seg['pct']*3.6;$parts[]=$seg['color'].' '.number_format($angle,3,'.','').'deg '.number_format($next,3,'.','').'deg';$angle=$next;}
if($uncovered>0){$next=360.0;$parts[]='#e2e8f0 '.number_format($angle,3,'.','').'deg 360deg';}
$gradient=$parts?'conic-gradient('.implode(',',$parts).')':'conic-gradient(#e2e8f0 0deg 360deg)';
$episodes=$db->query("SELECT e.*,s.name series_name,
    COUNT(DISTINCT d.id) subtitle_results,COUNT(DISTINCT d.provider) provider_count
    FROM episodes e JOIN series s ON s.id=e.series_id
    LEFT JOIN subtitle_discoveries d ON d.episode_id=e.id AND d.language='en'
    GROUP BY e.id ORDER BY s.name,e.season,e.episode_number")->fetchAll();
$fmt=static fn($n)=>number_format((int)$n,0,',','.');
?><!doctype html><html lang="pt-br"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta http-equiv="refresh" content="30"><title>Hard English — Catálogo de episódios</title>
<style>
:root{font-family:Inter,system-ui,sans-serif;color:#17212b;background:#f3f5f7}*{box-sizing:border-box}body{margin:0;padding:28px}main{max-width:1380px;margin:auto}h1{margin:0 0 6px;font-size:1.8rem}h2{font-size:1.15rem;margin:0 0 16px}.muted{color:#64748b}.layout{display:grid;grid-template-columns:minmax(260px,360px) 1fr;gap:18px;margin:22px 0}.panel,.metric{background:white;border:1px solid #dce3e9;border-radius:12px;padding:18px}.pie-wrap{display:grid;place-items:center;padding:12px}.pie{width:min(270px,70vw);aspect-ratio:1;border-radius:50%;background:<?=$gradient?>;position:relative}.pie:after{content:"";position:absolute;inset:28%;border-radius:50%;background:white}.pie-center{position:absolute;inset:0;display:grid;place-content:center;text-align:center;z-index:1}.pie-center strong{font-size:2rem}.pie-center span{font-size:.78rem;color:#64748b}.legend{display:grid;gap:8px;margin-top:12px}.legend-row{display:flex;align-items:center;gap:8px;font-size:.88rem}.dot{width:11px;height:11px;border-radius:3px;flex:none}.metrics{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;margin:18px 0}.metric span{display:block;color:#64748b;font-size:.84rem}.metric strong{font-size:1.65rem}.table-wrap{overflow:auto;max-height:650px}table{width:100%;border-collapse:collapse;font-size:.88rem}th,td{text-align:left;padding:9px;border-bottom:1px solid #e8edf1;white-space:nowrap}th{color:#64748b;font-weight:600;background:#f8fafc;position:sticky;top:0}td.num{text-align:right;font-variant-numeric:tabular-nums}.group{font-size:.78rem;color:#64748b}.hint{margin:14px 0 0;padding:12px;background:#eff6ff;border-radius:8px;color:#1e40af;font-size:.9rem}.bar{height:8px;background:#e2e8f0;border-radius:8px;overflow:hidden;min-width:100px}.bar>i{display:block;height:100%;background:#0f766e}.status{font-size:.78rem;color:#64748b}@media(max-width:850px){body{padding:14px}.layout{grid-template-columns:1fr}.metrics{grid-template-columns:1fr 1fr}}
</style></head><body><main>
<h1>Hard English — Catálogo de episódios</h1><p class="muted">O gráfico mede episódios com pelo menos uma legenda em inglês encontrada. Catalogar disponibilidade não baixa arquivos.</p>
<div class="metrics"><div class="metric"><span>Séries</span><strong><?=$fmt(count($series))?></strong></div><div class="metric"><span>Episódios catalogados</span><strong><?=$fmt($totalEpisodes)?></strong></div><div class="metric"><span>Episódios com legenda</span><strong><?=$fmt($coveredEpisodes)?></strong></div><div class="metric"><span>Cobertura em inglês</span><strong><?=number_format($coverage,1,',','.')?>%</strong></div></div>
<div class="layout"><section class="panel"><h2>Cobertura do corpus</h2><div class="pie-wrap"><div class="pie"><div class="pie-center"><strong><?=number_format($coverage,1,',','.')?>%</strong><span><?=$fmt($coveredEpisodes)?> / <?=$fmt($totalEpisodes)?> episódios</span></div></div></div>
<div class="legend"><div class="legend-row"><i class="dot" style="background:#0f766e"></i><span>Com legenda em inglês</span><strong style="margin-left:auto"><?=$fmt($coveredEpisodes)?></strong></div><div class="legend-row"><i class="dot" style="background:#e2e8f0"></i><span>Sem resultado encontrado</span><strong style="margin-left:auto"><?=$fmt($uncovered)?></strong></div></div>
<p class="hint">A cobertura é calculada por episódio único, não por quantidade de arquivos. A página atualiza a cada 30 segundos.</p></section>
<section class="panel"><h2>Inventário por série</h2><div class="table-wrap"><table><thead><tr><th>Série</th><th>Código</th><th>Grupo</th><th>Episódios</th><th>Com legenda</th><th>Cobertura</th></tr></thead><tbody>
<?php foreach($series as $s):$pct=(int)$s['episode_count']?((int)$s['covered_count']/(int)$s['episode_count']*100):0;?><tr><td><?=htmlspecialchars($s['name'],ENT_QUOTES,'UTF-8')?></td><td><code><?=htmlspecialchars($s['series_code'],ENT_QUOTES,'UTF-8')?></code></td><td class="group"><?=htmlspecialchars($s['selection_group'],ENT_QUOTES,'UTF-8')?></td><td class="num"><?=$fmt($s['episode_count'])?></td><td class="num"><?=$fmt($s['covered_count'])?></td><td><div class="bar"><i style="width:<?=number_format($pct,2,'.','')?>%"></i></div><span class="status"><?=number_format($pct,1,',','.')?>%</span></td></tr><?php endforeach;?>
</tbody></table></div><p class="status">O ranking comercial é preliminar e não interfere no cálculo da cobertura.</p></section></div>
<section class="panel"><h2>Catálogo completo de episódios (<?= $fmt(count($episodes)) ?>)</h2><div class="table-wrap"><table><thead><tr><th>Série</th><th>Código do episódio</th><th>Temporada</th><th>Episódio</th><th>Título</th><th>Exibição</th><th>Resultados de legenda</th><th>Provedores</th></tr></thead><tbody>
<?php foreach($episodes as $ep):?><tr><td><?=htmlspecialchars($ep['series_name'],ENT_QUOTES,'UTF-8')?></td><td><code><?=htmlspecialchars($ep['episode_code'],ENT_QUOTES,'UTF-8')?></code></td><td><?=$ep['season']===0?'Especial':(int)$ep['season']?></td><td><?=(int)$ep['episode_number']?></td><td><?=htmlspecialchars($ep['title'],ENT_QUOTES,'UTF-8')?></td><td><?=htmlspecialchars($ep['airdate']??'—',ENT_QUOTES,'UTF-8')?></td><td class="num"><?=(int)$ep['subtitle_results']?></td><td class="num"><?=(int)$ep['provider_count']?></td></tr><?php endforeach;?>
<?php if(!$episodes):?><tr><td colspan="8" class="muted">Execute o sincronizador de episódios para preencher o catálogo.</td></tr><?php endif;?></tbody></table></div></section>
</main></body></html>

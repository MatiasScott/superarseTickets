<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
$mode=$argv[1]??'--help';
if (!in_array($mode,['--recover','--audit','--reconcile','--exceptions','--help'],true)) exit(2);
if ($mode==='--help') {echo "--recover: un intento por error PHP historico; --audit: integridad; --reconcile: inventario Inbox Graph; --exceptions: filtro de reintentos\n";exit;}
define('ROOT_PATH',dirname(__DIR__)); define('APP_PATH',ROOT_PATH.'/app'); define('PUBLIC_PATH',ROOT_PATH.'/public'); define('STORAGE_PATH',ROOT_PATH.'/storage');
require_once APP_PATH.'/core/Helpers.php';
spl_autoload_register(static function(string $c):void {foreach(['core','services','models','controllers'] as $d){$p=APP_PATH.'/'.$d.'/'.$c.'.php';if(is_file($p)){require_once $p;return;}}});
date_default_timezone_set(app_config('timezone','America/Guayaquil'));
$db=Database::getInstance()->connection();
if ($db->query('SELECT DATABASE()')->fetchColumn()!=='superar1_iststicket') throw new RuntimeException('Base de produccion esperada no coincide');
if ($mode==='--exceptions') {
 $ids='33166,33167,33168,33169,33198,33199,33235,33236,33237,33238';
 $sql="SELECT DISTINCT m.graph_message_id FROM cola_adjuntos q JOIN ticket_mensajes m ON m.id=q.ticket_mensaje_id AND m.ticket_id=q.ticket_id AND BINARY m.cuenta_alias=BINARY q.account_alias WHERE q.id IN ($ids) AND q.processor='n8n' AND q.account_alias='acc15' AND q.estado='pendiente' AND m.graph_message_id IS NOT NULL AND m.graph_message_id<>'' AND NOT EXISTS (SELECT 1 FROM cola_adjuntos x WHERE x.ticket_mensaje_id=q.ticket_mensaje_id AND x.estado<>'procesado' AND x.id NOT IN ($ids))";
 $list=$db->query($sql)->fetchAll(PDO::FETCH_COLUMN);
 echo 'const atlasAcceptedExceptions = new Set('.json_encode($list,JSON_THROW_ON_ERROR).');'.PHP_EOL;
 echo 'const atlasSkipRetry = x => cfg.account_alias === "acc15" && atlasAcceptedExceptions.has(x.id);'.PHP_EOL;
 exit;
}
if ($mode==='--recover') {
 if ((int)$db->query("SELECT GET_LOCK('atlas_fase1_recovery',0)")->fetchColumn()!==1) throw new RuntimeException('Recuperacion ya activa');
 try {
  $dir=STORAGE_PATH.'/tickets/'.date('Y/m');
  if (!is_dir($dir) && !mkdir($dir,0775,true) && !is_dir($dir)) throw new RuntimeException('Directorio no disponible');
  $probe=tempnam($dir,'atlas_probe_'); if($probe===false) throw new RuntimeException('Almacenamiento no escribible'); unlink($probe);
  $ids=$db->query("SELECT id FROM cola_adjuntos WHERE processor='php' AND estado='error' AND created_at < '2026-12-08 00:00:00' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
  $service=new AttachmentProcessorService();
  foreach(array_chunk(array_map('intval',$ids),20) as $batch){$stats=$service->processPending(20,$batch);echo json_encode(['first'=>$batch[0],'last'=>end($batch)]+$stats).PHP_EOL;flush();}
 } finally {$db->query("SELECT RELEASE_LOCK('atlas_fase1_recovery')");}
}
if ($mode==='--audit') {
 foreach($db->query('SELECT processor,estado,COUNT(*) total FROM cola_adjuntos GROUP BY processor,estado') as $r) echo json_encode($r).PHP_EOL;
 $sql="SELECT q.id,q.ticket_id,q.ticket_mensaje_id,a.id attachment_id,a.ticket_id saved_ticket,a.ticket_mensaje_id saved_message,a.storage_path,a.sha256,a.size_bytes FROM cola_adjuntos q LEFT JOIN ticket_mensaje_adjuntos a ON a.cola_adjunto_id=q.id WHERE q.estado='procesado'";
 $bad=0;$total=0;$nohash=0;
 foreach($db->query($sql) as $r){$total++;$p=(string)$r['storage_path'];$h=(string)$r['sha256'];if(!$h)$nohash++;if(!$r['attachment_id'] || $r['ticket_id']!=$r['saved_ticket'] || $r['ticket_mensaje_id']!=$r['saved_message'] || !is_file($p) || filesize($p)!=(int)$r['size_bytes'] || ($h!=='' && !hash_equals($h,(string)hash_file('sha256',$p)))){echo 'INTEGRIDAD cola '.$r['id'].PHP_EOL;$bad++;}}
 echo json_encode(['checked'=>$total,'issues'=>$bad,'without_hash'=>$nohash]).PHP_EOL;
 echo "Excepciones aceptadas n8n: 33166,33167,33168,33169,33198,33199,33235,33236,33237,33238. No se modifican.\n";
}
if ($mode==='--reconcile') {
 $cfg=(require APP_PATH.'/config/mail.php')['graph'];if(rtrim($cfg['base_url'],'/')!=='https://graph.microsoft.com/v1.0')throw new RuntimeException('Graph URL no autorizada');
 $graph=new GraphClient($cfg);$accounts=(new MailboxService())->getAvailableAccounts();$allowed=explode(',', 'acc1,acc2,acc3,acc4,acc5,acc7,acc8,acc9,acc10,acc11,acc12,acc13,acc14,acc15,acc16');
 $end=gmdate('Y-m-d\TH:i:s\Z');$seen=[];$failed=0;
 $exact=$db->prepare('SELECT id FROM ticket_mensajes WHERE BINARY cuenta_alias=BINARY ? AND BINARY graph_message_id=BINARY ? LIMIT 1');
 $fallback=$db->prepare('SELECT id FROM ticket_mensajes WHERE BINARY cuenta_alias=BINARY ? AND BINARY internet_message_id=BINARY ? LIMIT 2');
 foreach($accounts as $a){$alias=$a['alias'];if(!in_array($alias,$allowed,true))continue;$seen[]=$alias;$path='/users/'.rawurlencode($a['email']).'/mailFolders/inbox/messages';$next=null;$pages=0;$counts=['exact'=>0,'alternate'=>0,'missing'=>0,'ambiguous'=>0];
 try {do {if(++$pages>10000)throw new RuntimeException('Limite paginas');
 if($next!==null){$u=parse_url($next);if(($u['scheme']??'')!=='https'||($u['host']??'')!=='graph.microsoft.com'||isset($u['user'])||isset($u['port'])||rawurldecode($u['path']??'')!==rawurldecode('/v1.0'.$path))throw new RuntimeException('nextLink invalido');$r=$graph->requestAbsolute('GET',$next);}else{$r=$graph->get($path,null,['$top'=>100,'$select'=>'id,internetMessageId,receivedDateTime','$filter'=>'receivedDateTime ge 2026-11-10T05:00:00Z and receivedDateTime lt '.$end]);}
 if(empty($r['ok'])||!is_array($r['body']['value']??null))throw new RuntimeException('Graph HTTP '.($r['status']??0));
 foreach($r['body']['value'] as $m){if(empty($m['id']))throw new RuntimeException('ID ausente');$exact->execute([$alias,$m['id']]);if($exact->fetchColumn()){$counts['exact']++;continue;}$matches=[];if(!empty($m['internetMessageId'])){$fallback->execute([$alias,$m['internetMessageId']]);$matches=$fallback->fetchAll(PDO::FETCH_COLUMN);}$status=count($matches)===1?'alternate':(count($matches)>1?'ambiguous':'missing');$counts[$status]++;if($status!=='alternate')echo json_encode(['alias'=>$alias,'status'=>$status,'graph_id'=>$m['id'],'received'=>$m['receivedDateTime']??null]).PHP_EOL;}
 $next=$r['body']['@odata.nextLink']??null;
 }while($next!==null);echo json_encode(['alias'=>$alias,'complete'=>true,'end'=>$end]+$counts).PHP_EOL;
 }catch(Throwable $e){$failed++;echo json_encode(['alias'=>$alias,'complete'=>false,'error'=>$e->getMessage()]+$counts).PHP_EOL;}}
 foreach(array_diff($allowed,$seen) as $alias){$failed++;echo "$alias NO DISPONIBLE\n";}if($failed)exit(1);
}

<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
$mode=$argv[1]??'--help';
if (!in_array($mode,['--recover','--audit','--reconcile','--exceptions','--regularize','--self-test','--help'],true)) exit(2);
function atlasNextLink(string $url, array $users, array $folders): bool {
 $u=parse_url($url);
 if (!$u || ($u['scheme']??'')!=='https' || strtolower($u['host']??'')!=='graph.microsoft.com' || isset($u['user'],$u['pass']) || isset($u['user']) || isset($u['port']) || isset($u['fragment']) || empty($u['query'])) return false;
 $path=rawurldecode($u['path']??'');
 foreach($users as $user) foreach($folders as $folder) {
  foreach(["/v1.0/users/$user/mailFolders/$folder/messages", "/v1.0/users/$user/mailFolders('$folder')/messages", "/v1.0/users('$user')/mailFolders('$folder')/messages"] as $expected) {
   if ($path===$expected) return true;
  }
 }
 return false;
}
if ($mode==='--self-test') {
 $base='https://graph.microsoft.com/v1.0/users/test@example.org/mailFolders';
 foreach([[$base.'/inbox/messages?$skip=100',true],[$base."('inbox')/messages?x=1",true],[$base.'/other/messages?x=1',false],['https://evil.example/v1.0/users/test@example.org/mailFolders/inbox/messages?x=1',false]] as [$url,$expected]) if(atlasNextLink($url,['test@example.org'],['inbox'])!==$expected) exit(1);
 echo "4 pruebas de paginacion OK\n";exit;
}
if ($mode==='--help') {echo "--recover: un intento por error PHP historico; --audit: integridad; --reconcile acc1: inventario Inbox Graph; --regularize: cerrar reservas antiguas sin token; --self-test: pruebas; --exceptions: filtro de reintentos\n";exit;}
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
if ($mode==='--regularize') {
 // Solo las dos reservas identificadas, sin token ni fecha y sin adjunto vinculado.
 $sql="UPDATE cola_adjuntos q SET estado='error', error='Excepcion historica: procesamiento sin reserva activa', claim_token=NULL, claimed_at=NULL WHERE q.processor='php' AND q.estado='procesando' AND q.claimed_at IS NULL AND (q.claim_token IS NULL OR q.claim_token='') AND q.intentos=1 AND ((q.id=940 AND q.ticket_id=664 AND q.account_alias='acc12') OR (q.id=28597 AND q.ticket_id=79044 AND q.account_alias='acc1')) AND NOT EXISTS (SELECT 1 FROM ticket_mensaje_adjuntos a WHERE a.cola_adjunto_id=q.id)";
 echo json_encode(['regularized'=>$db->exec($sql)]).PHP_EOL;
}
if ($mode==='--audit') {
 $summary=['linked_checked'=>0,'linked_issues'=>0,'legacy_queue_unlinked'=>0,'legacy_files_checked'=>0,'legacy_file_issues'=>0,'without_hash'=>0];
 $check=static function(array $r) use (&$summary):bool {
  $p=(string)$r['storage_path'];$h=(string)$r['sha256'];if($h==='')$summary['without_hash']++;
  $real=realpath($p);$roots=[realpath(STORAGE_PATH),realpath(PUBLIC_PATH.'/uploads'),realpath(ROOT_PATH.'/uploads')];$safe=false;
  foreach($roots as $root)if($root!==false && $real!==false && str_starts_with($real,$root.DIRECTORY_SEPARATOR))$safe=true;
  return $safe && is_file($real) && is_readable($real) && filesize($real)===(int)$r['size_bytes'] && ($h==='' || hash_equals($h,(string)hash_file('sha256',$real)));
 };
 $sql="SELECT q.id,q.ticket_id,q.ticket_mensaje_id,a.id attachment_id,a.ticket_id saved_ticket,a.ticket_mensaje_id saved_message,a.storage_path,a.sha256,a.size_bytes FROM cola_adjuntos q LEFT JOIN ticket_mensaje_adjuntos a ON a.cola_adjunto_id=q.id WHERE q.estado='procesado'";
 foreach($db->query($sql) as $r){if(!$r['attachment_id']){$summary['legacy_queue_unlinked']++;continue;}$summary['linked_checked']++;if(!$check($r)||$r['ticket_id']!=$r['saved_ticket']||$r['ticket_mensaje_id']!=$r['saved_message']){$summary['linked_issues']++;echo 'INTEGRIDAD cola '.$r['id'].PHP_EOL;}}
 foreach($db->query('SELECT a.id,a.storage_path,a.sha256,a.size_bytes,a.ticket_id,a.ticket_mensaje_id,m.ticket_id message_ticket FROM ticket_mensaje_adjuntos a LEFT JOIN ticket_mensajes m ON m.id=a.ticket_mensaje_id WHERE a.cola_adjunto_id IS NULL') as $r){$summary['legacy_files_checked']++;if(!$check($r)||$r['message_ticket']===null||$r['ticket_id']!=$r['message_ticket']){$summary['legacy_file_issues']++;echo 'INTEGRIDAD archivo '.$r['id'].PHP_EOL;}}
 echo json_encode($summary).PHP_EOL;
}
if ($mode==='--reconcile') {
 $cfg=(require APP_PATH.'/config/mail.php')['graph'];if(rtrim($cfg['base_url'],'/')!=='https://graph.microsoft.com/v1.0')throw new RuntimeException('Graph URL no autorizada');
 $graph=new GraphClient($cfg);$accounts=(new MailboxService())->getAvailableAccounts();$allowed=explode(',', 'acc1,acc2,acc3,acc4,acc5,acc7,acc8,acc9,acc10,acc11,acc12,acc13,acc14,acc15,acc16');
 if(isset($argv[2])){if($argv[2]!=='acc1')exit(2);$allowed=['acc1'];} $end='2026-12-08T18:14:09Z';$seen=[];$failed=0;
 $exact=$db->prepare('SELECT id FROM ticket_mensajes WHERE BINARY cuenta_alias=BINARY ? AND BINARY graph_message_id=BINARY ? LIMIT 1');
 $fallback=$db->prepare('SELECT id FROM ticket_mensajes WHERE BINARY cuenta_alias=BINARY ? AND BINARY internet_message_id=BINARY ? LIMIT 2');
 foreach($accounts as $a){$alias=$a['alias'];if(!in_array($alias,$allowed,true))continue;$seen[]=$alias;$path='/users/'.rawurlencode($a['email']).'/mailFolders/inbox/messages';$next=null;$pages=0;$counts=['exact'=>0,'alternate'=>0,'missing'=>0,'ambiguous'=>0];
 try {
 $users=[$a['email']];$folders=['inbox','Inbox'];
 $identity=$graph->get('/users/'.rawurlencode($a['email']),null,['$select'=>'id,userPrincipalName']);
 if(!empty($identity['ok'])){foreach(['id','userPrincipalName'] as $field)if(!empty($identity['body'][$field]))$users[]=$identity['body'][$field];}
 $folder=$graph->get('/users/'.rawurlencode($a['email']).'/mailFolders/inbox',null,['$select'=>'id']);
 if(!empty($folder['ok'])&&!empty($folder['body']['id']))$folders[]=$folder['body']['id'];
 do {if(++$pages>10000)throw new RuntimeException('Limite paginas');
 if($next!==null){if(!atlasNextLink($next,$users,$folders))throw new RuntimeException('nextLink invalido: formato no autorizado');$r=$graph->requestAbsolute('GET',$next);}else{$r=$graph->get($path,null,['$top'=>100,'$select'=>'id,internetMessageId,receivedDateTime','$filter'=>'receivedDateTime ge 2026-11-10T05:00:00Z and receivedDateTime lt '.$end]);}
 if(empty($r['ok'])||!is_array($r['body']['value']??null))throw new RuntimeException('Graph HTTP '.($r['status']??0));
 foreach($r['body']['value'] as $m){if(empty($m['id']))throw new RuntimeException('ID ausente');$exact->execute([$alias,$m['id']]);if($exact->fetchColumn()){$counts['exact']++;continue;}$matches=[];if(!empty($m['internetMessageId'])){$fallback->execute([$alias,$m['internetMessageId']]);$matches=$fallback->fetchAll(PDO::FETCH_COLUMN);}$status=count($matches)===1?'alternate':(count($matches)>1?'ambiguous':'missing');$counts[$status]++;if($status!=='alternate')echo json_encode(['alias'=>$alias,'status'=>$status,'graph_id'=>$m['id'],'received'=>$m['receivedDateTime']??null]).PHP_EOL;}
 $next=$r['body']['@odata.nextLink']??null;
 }while($next!==null);echo json_encode(['alias'=>$alias,'complete'=>true,'end'=>$end]+$counts).PHP_EOL;
 }catch(Throwable $e){$failed++;echo json_encode(['alias'=>$alias,'complete'=>false,'error'=>$e->getMessage()]+$counts).PHP_EOL;}}
 foreach(array_diff($allowed,$seen) as $alias){$failed++;echo "$alias NO DISPONIBLE\n";}if($failed)exit(1);
}

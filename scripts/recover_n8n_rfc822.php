<?php
declare(strict_types=1);
// Recuperacion excepcional, no es un worker ni un endpoint HTTP.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if (!in_array($argc, [1,2], true) || ($argc === 2 && !in_array($argv[1], ['--apply','--self-test'], true))) { exit(2); }
function matchesHeader(array $q, array $a): bool {
    return ($a['@odata.type'] ?? '') === '#microsoft.graph.itemAttachment'
        && is_string($a['id'] ?? null) && $a['id'] !== ''
        && ($a['name'] ?? null) === $q['nombre']
        && strtolower((string)($a['contentType'] ?? '')) === 'message/rfc822'
        && is_int($a['size'] ?? null) && $a['size'] === (int)$q['peso'] && $a['size'] > 0
        && is_bool($a['isInline'] ?? null) && $a['isInline'] === (bool)$q['es_inline'];
}
function chooseAttachment(array $q, array $items, array $original): array {
    $matches = array_values(array_filter($items, fn($a) => is_array($a) && matchesHeader($q,$a)));
    $same = array_values(array_filter($matches, fn($a) => $a['id'] === $q['graph_attachment_id']));
    if (count($same) === 1) return $same[0];
    // Sin ID estable, solo permitir un adjunto unico en ambos mensajes.
    if (count($items) !== 1 || count($original) !== 1 || count($matches) !== 1) throw new RuntimeException('Adjunto ambiguo o metadatos diferentes');
    return $matches[0];
}
if (($argv[1] ?? '') === '--self-test') {
    $q=['nombre'=>'correo','peso'=>123,'es_inline'=>0,'graph_attachment_id'=>'old'];
    $a=['@odata.type'=>'#microsoft.graph.itemAttachment','id'=>'new','name'=>'correo','contentType'=>'message/rfc822','size'=>123,'isInline'=>false];
    if (chooseAttachment($q,[$a],[$q])['id'] !== 'new') exit(1);
    foreach ([[$a,$a], [array_replace($a,['size'=>124])], [array_replace($a,['@odata.type'=>'#microsoft.graph.fileAttachment'])]] as $items) {
        try { chooseAttachment($q,$items,[$q]); exit(1); } catch (RuntimeException $e) {}
    }
    echo "4 comprobaciones de identidad OK\n"; exit;
}
define('ROOT_PATH',dirname(__DIR__)); define('APP_PATH',ROOT_PATH.'/app'); define('PUBLIC_PATH',ROOT_PATH.'/public'); define('STORAGE_PATH',ROOT_PATH.'/storage');
require_once APP_PATH.'/core/Helpers.php';
spl_autoload_register(static function(string $c): void { foreach (['core','services','models','controllers'] as $d) { $p=APP_PATH.'/'.$d.'/'.$c.'.php'; if(is_file($p)){require_once $p;return;} } });
date_default_timezone_set(app_config('timezone','America/Guayaquil'));
$apply=($argv[1]??'')==='--apply';
$ids=[33166,33167,33168,33169,33198,33199,33235,33236,33237,33238];
function checked(array $r): array { if (empty($r['ok']) || !is_array($r['body']??null)) throw new RuntimeException('Graph HTTP '.(int)($r['status']??0)); return $r['body']; }
function completeList(array $r): array { $b=checked($r); if (!empty($b['@odata.nextLink']) || !is_array($b['value']??null)) throw new RuntimeException('Lista incompleta; no se puede validar unicidad'); return $b['value']; }
function downloadMime(string $path, GraphTokenService $tokens): string {
    $t=$tokens->getAccessToken(); if(empty($t['ok'])) throw new RuntimeException('Token Graph no disponible');
    $ch=curl_init('https://graph.microsoft.com/v1.0'.$path); $raw=''; $max=26214400;
    curl_setopt_array($ch,[CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$t['access_token'],'Accept: application/octet-stream'],CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>90,CURLOPT_WRITEFUNCTION=>static function($ch,string $chunk) use (&$raw,$max): int { if(strlen($raw)+strlen($chunk)>$max)return 0; $raw.=$chunk;return strlen($chunk); }]);
    $ok=curl_exec($ch); $status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
    if(!$ok || $status!==200 || !preg_match('/\A[\x21-\x39\x3b-\x7e]+:/',$raw) || !preg_match('/\r?\n\r?\n/',$raw)) throw new RuntimeException('MIME no valido, descarga incompleta o limite excedido; HTTP '.$status);
    return $raw;
}
try {
    foreach(['N8N_INGEST_ENABLED','N8N_ATTACHMENTS_ENABLED'] as $flag) if(strtolower(trim((string)env($flag,'false')))!=='true') throw new RuntimeException('Integracion n8n deshabilitada');
    if(!in_array('acc15',array_map('trim',explode(',',(string)env('N8N_MANAGED_MAIL_ALIASES',''))),true)) throw new RuntimeException('acc15 no gestionada por n8n');
    $accounts=array_values(array_filter((new MailboxService())->getAvailableAccounts(),fn($a)=>$a['alias']==='acc15'));
    if(count($accounts)!==1 || strtolower($accounts[0]['email'])!=='informacion@superarse.edu.ec') throw new RuntimeException('Buzon no autorizado');
    $config=(require APP_PATH.'/config/mail.php')['graph'];
    if(rtrim($config['base_url'],'/')!=='https://graph.microsoft.com/v1.0') throw new RuntimeException('URL Graph no autorizada');
    $tokens=new GraphTokenService($config); $graph=new GraphClient($config,$tokens); $db=Database::getInstance()->connection();
    $stmt=$db->prepare('SELECT q.*, m.graph_message_id, m.internet_message_id, m.conversation_id, m.asunto FROM cola_adjuntos q JOIN ticket_mensajes m ON m.id=q.ticket_mensaje_id AND m.ticket_id=q.ticket_id AND BINARY m.cuenta_alias=BINARY q.account_alias WHERE q.id=? AND q.processor="n8n" AND q.account_alias="acc15" AND q.estado IN ("pendiente","error") AND q.mime_type="message/rfc822"');
    $all=$db->prepare('SELECT id FROM cola_adjuntos WHERE ticket_mensaje_id=?');
    $base='/users/'.rawurlencode($accounts[0]['email']).'/messages'; $fail=0;
    foreach($ids as $id) {
        $stmt->execute([$id]); $q=$stmt->fetch(); if(!$q){echo "$id OMITIDO (no pendiente elegible)\n";continue;}
        try {
            $old=(string)$q['graph_message_id']; $internet=(string)$q['internet_message_id'];
            if($old==='' || $internet==='' || !hash_equals(rtrim(strtr(base64_encode($old),'+/','-_'),'='),(string)$q['email_uid'])) throw new RuntimeException('Identidad original incompleta');
            $select='id,internetMessageId,conversationId,subject';
            $r=$graph->get($base.'/'.rawurlencode($old),null,['$select'=>$select]);
            if(($r['status']??0)===404) {
                $list=completeList($graph->get($base,null,['$filter'=>"internetMessageId eq '".str_replace("'","''",$internet)."'",'$select'=>$select,'$top'=>2]));
                if(count($list)!==1) throw new RuntimeException(count($list)===0?'Correo no localizado':'Correo ambiguo');
                $m=$list[0];
                if(empty($q['conversation_id']) || ($m['conversationId']??null)!==$q['conversation_id'] || trim((string)($m['subject']??''))!==trim((string)$q['asunto'])) throw new RuntimeException('Identidad alternativa no coincide');
            } else { $m=checked($r); if(($m['id']??null)!==$old) throw new RuntimeException('ID de mensaje diferente'); }
            if(($m['internetMessageId']??null)!==$internet || !is_string($m['id']??null) || $m['id']==='') throw new RuntimeException('Internet Message ID diferente');
            $path=$base.'/'.rawurlencode($m['id']).'/attachments';
            $items=completeList($graph->get($path,null,['$top'=>100]));
            $all->execute([$q['ticket_mensaje_id']]); $a=chooseAttachment($q,$items,$all->fetchAll());
            if(!$apply){echo "$id LOCALIZADO (sin escritura)\n";continue;}
            $raw=downloadMime($path.'/'.rawurlencode($a['id']).'/$value',$tokens);
            $result=(new AttachmentProcessorService())->ingestFromN8n(['account_alias'=>'acc15','graph_message_id'=>$old,'uid'=>$q['email_uid'],'graph_attachment_id'=>$q['graph_attachment_id'],'sha256'=>hash('sha256',$raw),'content_base64'=>base64_encode($raw),'graph_size'=>(int)$q['peso'],'size_bytes'=>strlen($raw),'source_verified'=>true]);
            unset($raw); if(empty($result['ok']) || (int)$result['ticket_id']!==(int)$q['ticket_id'] || (int)$result['ticket_mensaje_id']!==(int)$q['ticket_mensaje_id']) throw new RuntimeException('Confirmacion no coincide');
            echo "$id RECUPERADO\n";
        } catch(Throwable $e) {
            $fail++; $reason=$e instanceof RuntimeException && !($e instanceof PDOException) ? $e->getMessage() : 'Error interno de recuperacion';
            // No imprimir mensajes arbitrarios del backend ni credenciales.
            $reason=preg_match('/^(Graph HTTP [0-9]+|Lista incompleta; no se puede validar unicidad|Adjunto ambiguo o metadatos diferentes|Identidad original incompleta|Correo no localizado|Correo ambiguo|Identidad alternativa no coincide|ID de mensaje diferente|Internet Message ID diferente|Token Graph no disponible|MIME no valido, descarga incompleta o limite excedido; HTTP [0-9]+|Confirmacion no coincide)$/D',$reason)?$reason:'Error interno de recuperacion';
            if($apply){$u=$db->prepare('UPDATE cola_adjuntos SET intentos=intentos+1,error=? WHERE id=? AND processor="n8n" AND estado IN ("pendiente","error")');$u->execute([$reason,$id]);}
            echo "$id PENDIENTE: $reason\n";
        }
    }
    exit($fail?1:0);
} catch(Throwable $e){fwrite(STDERR,"No se pudo iniciar la recuperacion; revisar configuracion y conectividad.\n");exit(2);}

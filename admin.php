<?php
declare(strict_types=1);
/* Panou pentru auditorul PDF. PHP 8.1+, cURL, PDO. Puneti in spatele HTTPS si autentificarii. */
ini_set('display_errors','0');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');
session_start(['cookie_httponly'=>true,'cookie_secure'=>!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off','cookie_samesite'=>'Strict']);
$configFile=__DIR__.'/config.php';
if (!is_file($configFile)) { http_response_code(503); exit('Configurati mai intai config.php.'); }
$c=require $configFile;
$adminPassword=getenv('AUDIT_ADMIN_PASSWORD') ?: '';
if (strlen($adminPassword) < 12) { http_response_code(503); exit('Setati AUDIT_ADMIN_PASSWORD (minimum 12 caractere).'); }
function esc(string $v): string {return htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function hostOK(string $url): bool { $p=parse_url($url);return is_array($p) && ($p['scheme']??'')==='https' && strtolower($p['host']??'')==='biblioteca-digitala.ro' && !isset($p['user']) && !isset($p['pass']); }
function filenameFrom(string $url): string {parse_str(parse_url($url,PHP_URL_QUERY)??'',$q);return (string)($q['filename']??basename(parse_url($url,PHP_URL_PATH)??''));}
function proposed(string $url): ?string {
    if (!hostOK($url)) return null;
    $parts=parse_url($url);if (!is_array($parts)) return null;
    parse_str($parts['query']??'',$q);
    if (!isset($q['filename']) || !is_string($q['filename']) || !preg_match('/\.pd$/i',$q['filename'])) return null;
    $q['filename'].='f';
    // Pastreaza toate celelalte perechi din query. Se modifica doar valoarea filename.
    $newQuery=http_build_query($q,'','&',PHP_QUERY_RFC3986);
    return $parts['scheme'].'://'.$parts['host'].($parts['path']??'/').'?'.$newQuery;
}
function probe(string $url): array {
    if (!hostOK($url)) return [false,'Domeniu nepermis',0];
    $buffer='';$limit=8192;
    $h=curl_init($url);
    curl_setopt_array($h,[CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>8,CURLOPT_TIMEOUT=>20,
        CURLOPT_RANGE=>'0-8191',CURLOPT_USERAGENT=>'BibliotecaPDFAdmin/2.0',
        CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
        CURLOPT_HTTPHEADER=>['Accept: application/pdf,*/*;q=0.5'],
        CURLOPT_WRITEFUNCTION=>static function($ch,string $data)use(&$buffer,$limit):int {$remaining=$limit-strlen($buffer);if($remaining<=0)return 0;$buffer.=substr($data,0,$remaining);return min(strlen($data),$remaining);}
    ]);
    curl_exec($h);$code=(int)curl_getinfo($h,CURLINFO_RESPONSE_CODE);$error=curl_error($h);curl_close($h);
    $ok=in_array($code,[200,206],true)&&str_starts_with($buffer,'%PDF-');
    return [$ok,$ok?'Semnatura PDF verificata':('HTTP '.$code.($error?' / '.$error:'').' / lipseste %PDF-'),$code];
}
function pdfOnDisk(string $url,string $root): string {
    if ($root==='' || !is_dir($root)) return 'Verificare locala neconfigurata';
    $name=filenameFrom($url);
    if ($name==='' || basename($name)!==$name || str_contains($name,"\0")) return 'Nume de fisier nesigur';
    $path=realpath(rtrim($root,'/\\').DIRECTORY_SEPARATOR.$name);
    $base=realpath($root);
    if (!$path || !$base || !str_starts_with($path,$base.DIRECTORY_SEPARATOR) || !is_file($path)) return 'Fisier local negasit (cautare exacta in folderul configurat)';
    $f=@fopen($path,'rb');if(!$f)return 'Fisier local inaccesibil';$sig=fread($f,5);fclose($f);
    return $sig==='%PDF-'?'Fisier PDF local confirmat':'Fisier local fara semnatura PDF';
}
function ident(string $s): string { if(!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D',$s))throw new RuntimeException('Identificator DB invalid');return $s; }
function dbConnection(array $db): PDO {
    if(empty($db['dsn'])) throw new RuntimeException('Baza de date nu este configurata');
    return new PDO($db['dsn'],$db['user']??'',$db['password']??'',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
}
function repair(array $cfg,string $old,string $new): string {
    $db=$cfg['db']??[];$table=ident((string)($db['table']??''));$col=ident((string)($db['column']??''));
    $mode=$db['value_type']??'url';if(!in_array($mode,['url','filename'],true))throw new RuntimeException('value_type invalid');
    $a=$mode==='filename'?filenameFrom($old):$old;
    $b=$mode==='filename'?filenameFrom($new):$new;
    $pdo=dbConnection($db);$pdo->beginTransaction();
    try {
        $st=$pdo->prepare("SELECT COUNT(*) FROM `$table` WHERE `$col` = :value");$st->execute(['value'=>$a]);$matches=(int)$st->fetchColumn();
        if($matches!==1)throw new RuntimeException("Gasite $matches inregistrari; reparatia automata necesita exact una");
        $st=$pdo->prepare("UPDATE `$table` SET `$col` = :newval WHERE `$col` = :oldval");
        $st->execute(['newval'=>$b,'oldval'=>$a]);
        if($st->rowCount()!==1)throw new RuntimeException('Actualizarea nu a afectat exact o inregistrare');
        $pdo->commit();
        $log=['utc'=>gmdate('c'),'old'=>$a,'new'=>$b,'from_url'=>$old,'to_url'=>$new,'operation'=>'DB_UPDATE'];
        // jurnalul se pastreaza in afara directorului public; protejati accesul.
        if(!is_file($cfg['audit_log']) && !is_dir(dirname($cfg['audit_log'])))throw new RuntimeException('Director jurnal inexistent (actualizarea DB a fost executata)');
        if(file_put_contents($cfg['audit_log'],json_encode($log,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE)."\n",FILE_APPEND|LOCK_EX)===false)throw new RuntimeException('Actualizare efectuata, dar jurnalul nu s-a putut scrie');
        return 'REPARAT: inregistrarea a fost actualizata. Reexecutati auditul pentru confirmare.';
    } catch(Throwable $e) { if($pdo->inTransaction())$pdo->rollBack();throw $e; }
}
function rows(string $path): array {
    if(!is_file($path))return [];
    $f=fopen($path,'rb');if(!$f)return [];
    $headers=fgetcsv($f,0,';');if(!$headers){fclose($f);return [];}
    $headers[0]=preg_replace('/^\xEF\xBB\xBF/','',$headers[0]);$res=[];
    while(($v=fgetcsv($f,0,';'))!==false){if(count($v)!==count($headers))continue;$r=array_combine($headers,$v);if(empty($r['link_descarcare']))continue;$res[]=$r;if(count($res)>=5000)break;}
    fclose($f);return $res;
}
if(empty($_SESSION['csrf']))$_SESSION['csrf']=bin2hex(random_bytes(24));
$message='';$verified=[];
if($_SERVER['REQUEST_METHOD']==='POST') {
  if(!hash_equals($_SESSION['csrf'],(string)($_POST['csrf']??''))){http_response_code(403);exit('CSRF invalid');}
  $action=(string)($_POST['action']??'');
  if($action==='login') { if(hash_equals($adminPassword,(string)($_POST['password']??''))){session_regenerate_id(true);$_SESSION['logged_in']=true;$message='Autentificat';}else{$message='Parola incorecta';} }
  elseif($action==='logout'){unset($_SESSION['logged_in'],$_SESSION['verified']);$message='Deconectat';}
  elseif(!empty($_SESSION['logged_in']) && in_array($action,['verify','repair'],true)){
    $old=(string)($_POST['old']??'');$new=proposed($old);
    $valid=false;foreach(rows($c['report_csv']) as $r){if(hash_equals($old,$r['link_descarcare'])){$valid=true;break;}}
    if(!$valid || $new===null){$message='Link neeligibil pentru reparatie';}
    else {
      try {
        if($action==='verify') {
           [$ok,$detail]=probe($new);
           $disk=pdfOnDisk($new,(string)($c['pdf_root']??''));
           if($ok){$_SESSION['verified'][hash('sha256',$old.'|'.$new)]=time();$message='VERIFICAT: '.$detail.'. '.$disk;}
           else {$message='NU REPARATI: '. $detail . '. '.$disk;}
        } else {
           $key=hash('sha256',$old.'|'.$new);$t=(int)($_SESSION['verified'][$key]??0);
           if($t===0 || time()-$t>300) throw new RuntimeException('Verificati mai intai propunerea; validarea expira dupa 5 minute');
           [$ok,$detail]=probe($new);if(!$ok)throw new RuntimeException('Linkul corectat nu mai livreaza PDF: '.$detail);
           $message=repair($c,$old,$new);unset($_SESSION['verified'][$key]);
        }
      }catch(Throwable $e){$message='EROARE: '.$e->getMessage();}
    }
  }
}
$logged=!empty($_SESSION['logged_in']);$all=$logged?rows($c['report_csv']):[];
?><!doctype html><html lang="ro"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Audit PDF — Biblioteca</title><style>
body{font:15px/1.5 system-ui,Arial,sans-serif;background:#f3f5f8;color:#1e293b;max-width:1200px;margin:35px auto;padding:0 16px}h1{font-size:26px}table{border-collapse:collapse;width:100%;background:white}th,td{padding:12px;border-bottom:1px solid #e4e8ee;text-align:left;vertical-align:top}th{background:#e8edf5}td{overflow-wrap:anywhere}code{font-size:12px}button{background:#0d6da8;color:white;border:0;padding:9px 15px;border-radius:6px;cursor:pointer}button.fix{background:#087e56}button:disabled{background:#9da6af}input{padding:9px}.notice{background:#fff6dd;border:1px solid #e7c665;padding:13px;margin:16px 0}small{color:#64748b}form{display:inline-block;margin:3px}a{color:#086ba4}</style></head><body><h1>Audit linkuri PDF</h1><p>Verificare si reparare controlata. Repararea automata este disponibila numai pentru extensia <code>.pd → .pdf</code> si doar dupa validare.</p>
<?php if($message!==''):?><div class="notice"><?=esc($message)?></div><?php endif;?>
<?php if(!$logged):?><form method="post"><input type="hidden" name="csrf" value="<?=esc($_SESSION['csrf'])?>"><input type="hidden" name="action" value="login"><label>Parola administrator <input type="password" name="password" required></label><button>Autentificare</button></form>
<?php else: ?><form method="post"><input type="hidden" name="csrf" value="<?=esc($_SESSION['csrf'])?>"><input type="hidden" name="action" value="logout"><button>Deconectare</button></form>
<p><b><?=count($all)?></b> randuri in raport. Raportul se produce cu <code>php audit.php pages.txt raport_linkuri.csv</code>. Verificati ca schema DB este configurata inainte de reparatii.</p>
<table><thead><tr><th>Pagina sursa</th><th>Link defect / diagnostic</th><th>Propunere</th><th>Actiuni</th></tr></thead><tbody>
<?php foreach($all as $row): $old=$row['link_descarcare'];$new=proposed($old);$key=$new?hash('sha256',$old.'|'.$new):'';$recent=$key && time()-(int)($_SESSION['verified'][$key]??0)<=300; ?>
<tr><td><a href="<?=esc($row['pagina_publicatie'])?>" rel="noreferrer" target="_blank">Pagina publicatiei</a></td><td><code><?=esc($old)?></code><p><b><?=esc($row['status']??'')?></b> — <?=esc($row['detalii']??'')?></p></td><td><?= $new?'<code>'.esc($new).'</code>':'<small>Nicio corectie automata sigura</small>' ?></td><td>
<?php if($new):?><form method="post"><input type="hidden" name="csrf" value="<?=esc($_SESSION['csrf'])?>"><input type="hidden" name="action" value="verify"><input type="hidden" name="old" value="<?=esc($old)?>"><button>VERIFICA PDF</button></form>
<form method="post" onsubmit="return confirm('Confirmati modificarea inregistrarii din baza de date?');"><input type="hidden" name="csrf" value="<?=esc($_SESSION['csrf'])?>"><input type="hidden" name="action" value="repair"><input type="hidden" name="old" value="<?=esc($old)?>"><button class="fix" <?= $recent?'':'disabled' ?>>REPARA</button></form><?php else:?><small>Necesita interventie manuala</small><?php endif;?></td></tr>
<?php endforeach;?></tbody></table><?php endif;?></body></html>

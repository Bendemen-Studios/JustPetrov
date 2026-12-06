<?php

declare(strict_types=1);

// Shared JustPetrov admin authentication. Credentials remain in the server .env.
$envFile = dirname(__DIR__) . '/.env';
if (is_readable($envFile)) {
    foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) continue;
        [$key, $value] = explode('=', $line, 2);
        $key = trim($key); $value = trim($value);
        if (($value[0] ?? '') === '"' && str_ends_with($value, '"')) $value = substr($value, 1, -1);
        if (($value[0] ?? '') === "'" && str_ends_with($value, "'")) $value = substr($value, 1, -1);
        if ($key !== '' && getenv($key) === false) putenv($key . '=' . $value);
    }
}

session_name('jp_admin');
session_set_cookie_params(['httponly'=>true,'secure'=>(!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off'),'samesite'=>'Strict','path'=>'/admin/']);
session_start();
if (!empty($_SESSION['authenticated']) && !empty($_SESSION['authenticated_expires']) && time() >= (int) $_SESSION['authenticated_expires']) {
    $_SESSION = [];
}
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

const USERNAME = 'bendemen';
const CODE_TTL = 600;
const LOGIN_TTL = 43200;
const MAX_CODE_ATTEMPTS = 5;
const SMTP_HOST = 'JustPetrov.com';
const SMTP_PORT = 465;
const SMTP_USER = 'automail@justpetrov.com';
const ADMIN_EMAIL = 'ben@justpetrov.com';
const FROM_NAME = 'Automail | JustPetrov';
const QUOTA_LOG = __DIR__ . '/../stats/quota-log.json';

function out(bool $ok,string $message='',array $extra=[]): never { http_response_code($ok?200:400); echo json_encode(array_merge(['ok'=>$ok,'message'=>$message],$extra),JSON_UNESCAPED_SLASHES); exit; }
function input(): array { $d=json_decode(file_get_contents('php://input') ?: '{}',true); return is_array($d)?$d:[]; }
function clientIp(): string {
    $candidates = [];
    if (!empty($_SERVER['HTTP_CF_CONNECTING_IP'])) $candidates[] = $_SERVER['HTTP_CF_CONNECTING_IP'];
    if (!empty($_SERVER['HTTP_X_REAL_IP'])) $candidates[] = $_SERVER['HTTP_X_REAL_IP'];
    if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        foreach (explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']) as $forwarded) $candidates[] = trim($forwarded);
    }
    $candidates[] = $_SERVER['REMOTE_ADDR'] ?? '';

    foreach ($candidates as $ip) {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) return $ip;
    }
    foreach ($candidates as $ip) {
        if (filter_var($ip, FILTER_VALIDATE_IP)) return $ip;
    }
    return 'unknown';
}

function originLocation(): string {
    $ip = clientIp();
    if ($ip === 'unknown') return 'Unknown';

    $url = 'https://ipapi.co/' . rawurlencode($ip) . '/json/';
    $ch = curl_init($url);
    if ($ch === false) return 'Unknown';
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 5,
        CURLOPT_HTTPHEADER => ['Accept: application/json', 'User-Agent: JustPetrov-Admin/1.0'],
    ]);
    $json = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if (!is_string($json) || $status < 200 || $status >= 300) return 'Unknown';
    $d = json_decode($json, true);
    if (!is_array($d) || !empty($d['error'])) return 'Unknown';

    $city = trim((string)($d['city'] ?? ''));
    $country = trim((string)($d['country_name'] ?? ''));
    return trim($country . ($city !== '' && $country !== '' ? ' — ' : '') . $city) ?: 'Unknown';
}
function smtpRead($fp): string { $r=''; while(($line=fgets($fp,515))!==false){$r.=$line;if(strlen($line)<4||$line[3]!=='-')break;}return$r; }
function smtpExpect($fp,int $code): void { $r=smtpRead($fp);if((int)substr($r,0,3)!==$code)throw new RuntimeException('SMTP error: '.trim($r)); }
function smtpCommand($fp,string $command,int $code): void { fwrite($fp,$command."\r\n");smtpExpect($fp,$code); }
function sendAuthMail(string $code,string $location): void {
    $password = getenv('SMTP_PASS') ?: '';
    if ($password === '') throw new RuntimeException('SMTP_PASS is not configured on the server.');

    $headerPath = dirname(__DIR__) . '/assets/automail-header.png';
    $signaturePath = dirname(__DIR__) . '/assets/automail-signature.png';
    if (!is_readable($headerPath) || !is_readable($signaturePath)) {
        throw new RuntimeException('Automail header/signature image is missing or unreadable.');
    }

    $fp = @stream_socket_client('ssl://' . SMTP_HOST . ':' . SMTP_PORT, $errno, $errstr, 10, STREAM_CLIENT_CONNECT);
    if (!$fp) throw new RuntimeException('SMTP connection failed: ' . $errstr);

    stream_set_timeout($fp, 10);

    try {
        smtpExpect($fp, 220);
        smtpCommand($fp, 'EHLO justpetrov.com', 250);
        smtpCommand($fp, 'AUTH LOGIN', 334);
        smtpCommand($fp, base64_encode(SMTP_USER), 334);
        smtpCommand($fp, base64_encode($password), 235);
        smtpCommand($fp, 'MAIL FROM:<' . SMTP_USER . '>', 250);
        smtpCommand($fp, 'RCPT TO:<' . ADMIN_EMAIL . '>', 250);

        fwrite($fp, "DATA\r\n");
        smtpExpect($fp, 354);

        $safeLocation = htmlspecialchars($location, ENT_QUOTES, 'UTF-8');
        $safeCode = htmlspecialchars($code, ENT_QUOTES, 'UTF-8');

        $body = "Reden: Admin Toegang\r\n"
            . "Page: Admin Dashboard Login\r\n"
            . "Origin: " . $location . "\r\n\r\n"
            . "Your authentication code is: " . $code . "\r\n"
            . "This code expires in 10 minutes.\r\n";

        $headerCid = 'automail-header';
        $signatureCid = 'automail-signature';

        $htmlBody = '<div style="font-family:Arial,sans-serif;color:#111;line-height:1.5">'
            . '<p style="margin:0 0 20px"><img src="cid:' . $headerCid . '" alt="Automail" width="100%" style="display:block;width:100%;max-width:100%;height:auto"></p>'
            . '<p>Reden: Admin Toegang<br>Page: Admin Dashboard Login<br>Origin: ' . $safeLocation . '</p>'
            . '<p><strong>Your authentication code is: ' . $safeCode . '</strong><br>This code expires in 10 minutes.</p>'
            . '<p style="margin:28px 0 0"><img src="cid:' . $signatureCid . '" alt="Automail signature" width="100%" style="display:block;width:100%;max-width:100%;height:auto"></p>'
            . '</div>';

        $boundary = '=_JustPetrov_' . bin2hex(random_bytes(8));
        $headerData = base64_encode((string) file_get_contents($headerPath));
        $signatureData = base64_encode((string) file_get_contents($signaturePath));

        $message = "From: " . FROM_NAME . " <" . SMTP_USER . ">\r\n"
            . "To: " . ADMIN_EMAIL . "\r\n"
            . "Subject: Admin Code Requested\r\n"
            . "Date: " . date(DATE_RFC2822) . "\r\n"
            . "MIME-Version: 1.0\r\n"
            . "Content-Type: multipart/related; boundary=\"" . $boundary . "\"\r\n"
            . "\r\n"
            . "--" . $boundary . "\r\n"
            . "Content-Type: text/plain; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: 8bit\r\n\r\n"
            . $body . "\r\n"
            . "--" . $boundary . "\r\n"
            . "Content-Type: text/html; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: 8bit\r\n\r\n"
            . $htmlBody . "\r\n"
            . "--" . $boundary . "\r\n"
            . "Content-Type: image/png; name=\"automail-header.png\"\r\n"
            . "Content-Transfer-Encoding: base64\r\n"
            . "Content-ID: <" . $headerCid . ">\r\n"
            . "Content-Disposition: inline; filename=\"automail-header.png\"\r\n\r\n"
            . $headerData . "\r\n"
            . "--" . $boundary . "\r\n"
            . "Content-Type: image/png; name=\"automail-signature.png\"\r\n"
            . "Content-Transfer-Encoding: base64\r\n"
            . "Content-ID: <" . $signatureCid . ">\r\n"
            . "Content-Disposition: inline; filename=\"automail-signature.png\"\r\n\r\n"
            . $signatureData . "\r\n"
            . "--" . $boundary . "--\r\n";

        fwrite($fp, $message . "\r\n.\r\n");
        smtpExpect($fp, 250);
        fwrite($fp, "QUIT\r\n");
    } finally {
        fclose($fp);
    }
}

$action=(string)($_GET['action']??'');$data=input();$passwordHash=getenv('ADMIN_PASSWORD_HASH')?:'';
if($action==='status'){if(!empty($_SESSION['authenticated']) && !empty($_SESSION['authenticated_expires']) && time() < (int)$_SESSION['authenticated_expires'])out(true,'',['authenticated'=>true,'expiresAt'=>(int)$_SESSION['authenticated_expires']]);out(true,'',['authenticated'=>false]);}
if($action==='logout'){$_SESSION=[];if(ini_get('session.use_cookies')){$p=session_get_cookie_params();setcookie(session_name(),'',time()-42000,$p['path'],'',(bool)$p['secure'],(bool)$p['httponly']);}session_destroy();out(true,'Logged out.');}
if($action==='request'){if($passwordHash==='')out(false,'ADMIN_PASSWORD_HASH is not configured on the server.');$user=(string)($data['username']??'');$pass=(string)($data['password']??'');if(!hash_equals(USERNAME,$user)||!hash_equals($passwordHash,hash('sha256',$pass))){usleep(250000);out(false,'INVALID LOGIN');}$now=time();$last=(int)($_SESSION['last_code_request']??0);if($last&&$now-$last<30)out(false,'Please wait before requesting another code.');$code=(string)random_int(100000,999999);$_SESSION['auth_code_hash']=hash('sha256',$code);$_SESSION['auth_code_expires']=$now+CODE_TTL;$_SESSION['auth_code_attempts']=0;$_SESSION['last_code_request']=$now;$_SESSION['pending_login']=true;try{sendAuthMail($code,originLocation());}catch(Throwable $e){unset($_SESSION['auth_code_hash'],$_SESSION['auth_code_expires'],$_SESSION['pending_login']);error_log('Admin 2FA mail failed: '.$e->getMessage());out(false,'2FA email could not be sent. Check the server SMTP configuration.');}out(true,'AUTH CODE REQUESTED');}
if($action==='verify'){if(empty($_SESSION['pending_login'])||empty($_SESSION['auth_code_hash']))out(false,'No active authentication request.');if(time()>(int)($_SESSION['auth_code_expires']??0))out(false,'AUTH CODE EXPIRED');if((int)($_SESSION['auth_code_attempts']??0)>=MAX_CODE_ATTEMPTS)out(false,'TOO MANY ATTEMPTS');$_SESSION['auth_code_attempts']++;$code=trim((string)($data['code']??''));if(!preg_match('/^\d{6}$/',$code)||!hash_equals((string)$_SESSION['auth_code_hash'],hash('sha256',$code)))out(false,'INVALID AUTH CODE');session_regenerate_id(true);$_SESSION['authenticated']=true;$_SESSION['authenticated_at']=time();$_SESSION['authenticated_expires']=time()+LOGIN_TTL;unset($_SESSION['pending_login'],$_SESSION['auth_code_hash'],$_SESSION['auth_code_expires'],$_SESSION['auth_code_attempts']);out(true,'AUTHENTICATED',['authenticated'=>true,'expiresIn'=>LOGIN_TTL]);}
if($action==='check'){if(empty($_SESSION['authenticated'])||empty($_SESSION['authenticated_expires'])||time()>=(int)$_SESSION['authenticated_expires']){$_SESSION=[];out(false,'UNAUTHORIZED');}out(true,'AUTHORIZED',['authenticated'=>true,'expiresAt'=>(int)$_SESSION['authenticated_expires']]);}
if($action==='import_history'){
    if(empty($_SESSION['authenticated'])||empty($_SESSION['authenticated_expires'])||time()>=(int)$_SESSION['authenticated_expires'])out(false,'UNAUTHORIZED');
    if($_SERVER['REQUEST_METHOD']!=='POST')out(false,'POST required.');
    if(!class_exists('ZipArchive'))out(false,'The PHP ZIP extension (ZipArchive) is required on the server.');
    if(!isset($_FILES['history_zip'])||($_FILES['history_zip']['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK)out(false,'Upload a valid Spotify data ZIP file.');
    $upload=$_FILES['history_zip'];
    if((int)$upload['size']>100*1024*1024)out(false,'ZIP file is too large. Maximum size is 100 MB.');
    $zip=new ZipArchive();
    if($zip->open((string)$upload['tmp_name'])!==true)out(false,'Could not open the ZIP archive.');
    $historyPath=dirname(__DIR__).'/stats/listening.json';
    $dataPath=dirname(__DIR__).'/stats/data.json';
    $history=['processed'=>[],'days'=>[]];
    if(is_readable($historyPath)){$saved=json_decode((string)file_get_contents($historyPath),true);if(is_array($saved))$history=$saved;}
    $history['processed']=is_array($history['processed']??null)?$history['processed']:[];
    $history['days']=is_array($history['days']??null)?$history['days']:[];
    $processed=[];
    foreach($history['processed'] as $existingKey){
        $parts=explode('|',(string)$existingKey);
        if(count($parts)<2)continue;
        $existingTrackId=(string)array_pop($parts);
        $existingTimestamp=implode('|',$parts);
        try{$existingEpoch=(new DateTimeImmutable($existingTimestamp))->getTimestamp();$processed[$existingEpoch.'|'.$existingTrackId]=true;}catch(Throwable){}
    }
    $added=0;$duplicates=0;$filesRead=0;$invalid=0;
    $tz=new DateTimeZone('Europe/Amsterdam');
    try{
        for($i=0;$i<$zip->numFiles;$i++){
            $entry=$zip->statIndex($i);
            if(!$entry||!preg_match('/Streaming_History.*\.json$/i',(string)$entry['name']))continue;
            if((int)($entry['size']??0)>50*1024*1024)continue;
            $raw=$zip->getFromIndex($i);
            if(!is_string($raw))continue;
            $rows=json_decode($raw,true);
            if(!is_array($rows))continue;
            $filesRead++;
            foreach($rows as $row){
                if(!is_array($row)){$invalid++;continue;}
                $endTime=(string)($row['endTime']??'');
                $ms=max(0,(int)($row['msPlayed']??0));
                $uri=(string)($row['spotifyTrackUri']??'');
                if($endTime===''||$ms<=0||!str_starts_with($uri,'spotify:track:')){$invalid++;continue;}
                $trackId=substr($uri,14);
                if($trackId===''){$invalid++;continue;}
                try{$played=(new DateTimeImmutable($endTime,$tz))->setTimezone($tz);}catch(Throwable){$invalid++;continue;}
                $key=$played->getTimestamp().'|'.$trackId;
                if(isset($processed[$key])){$duplicates++;continue;}
                $date=$played->format('Y-m-d');
                if(!isset($history['days'][$date])||!is_array($history['days'][$date]))$history['days'][$date]=['minutes'=>0,'tracks'=>[]];
                $history['days'][$date]['minutes']+=(float)$ms/60000;
                $artist=trim((string)($row['artistName']??'Unknown artist'))?:'Unknown artist';
                $name=trim((string)($row['trackName']??'Unknown track'))?:'Unknown track';
                $trackUrl='https://open.spotify.com/track/'.$trackId;
                if(!isset($history['days'][$date]['tracks'][$trackId]))$history['days'][$date]['tracks'][$trackId]=['name'=>$name,'artist'=>$artist,'url'=>$trackUrl,'artistUrl'=>'#','plays'=>0];
                $history['days'][$date]['tracks'][$trackId]['plays']++;
                $history['processed'][]=$played->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s.v\\Z').'|'.$trackId;
                $processed[$key]=true;$added++;
            }
        }
        if($filesRead===0)out(false,'No Spotify Streaming_History JSON files were found in this ZIP.');
        $history['processed']=array_keys($processed);
        $write=function(string $path,string $contents):void{$tmp=$path.'.tmp';if(file_put_contents($tmp,$contents,LOCK_EX)===false||!rename($tmp,$path)){@unlink($tmp);throw new RuntimeException('Could not save '.basename($path));}};
        $write($historyPath,json_encode($history,JSON_UNESCAPED_SLASHES));
        $data=[];if(is_readable($dataPath)){$savedData=json_decode((string)file_get_contents($dataPath),true);if(is_array($savedData))$data=$savedData;}
        $totals=['year'=>[],'month'=>[],'week'=>[],'day'=>[]];
        foreach($history['days'] as $date=>$day){
            if(!preg_match('/^\d{4}-\d{2}-\d{2}$/',(string)$date)||!is_array($day))continue;
            $seconds=max(0,(int)round((float)($day['minutes']??0)*60));
            $totals['day'][$date]=($totals['day'][$date]??0)+$seconds;
            $year=substr($date,0,4);$month=substr($date,0,7);
            $totals['year'][$year]=($totals['year'][$year]??0)+$seconds;
            $totals['month'][$month]=($totals['month'][$month]??0)+$seconds;
            $dt=DateTimeImmutable::createFromFormat('!Y-m-d',$date,$tz);
            if($dt){$week=$dt->modify('monday this week')->format('Y-m-d');$totals['week'][$week]=($totals['week'][$week]??0)+$seconds;}
        }
        $best=static function(array $values,callable $label):array{if(!$values)return['seconds'=>0,'period'=>'NO DATA YET'];arsort($values,SORT_NUMERIC);$key=(string)array_key_first($values);return['seconds'=>(int)$values[$key],'period'=>$label($key)];};
        $months=['JANUARY','FEBRUARY','MARCH','APRIL','MAY','JUNE','JULY','AUGUST','SEPTEMBER','OCTOBER','NOVEMBER','DECEMBER'];
        $data['records']=[
            'year'=>$best($totals['year'],static fn($k)=>$k),
            'month'=>$best($totals['month'],static fn($k)=>$months[(int)substr($k,5,2)-1].' '.substr($k,0,4)),
            'week'=>$best($totals['week'],static function($k)use($tz,$months){$dt=DateTimeImmutable::createFromFormat('!Y-m-d',$k,$tz);return $dt?$months[(int)$dt->format('n')-1].' '.$dt->format('Y').' / WEEK '.(int)ceil((int)$dt->format('j')/7):$k;}),
            'day'=>$best($totals['day'],static function($k){$dt=DateTimeImmutable::createFromFormat('!Y-m-d',$k);return $dt?$dt->format('d/m/Y'):$k;})
        ];
        $write($dataPath,json_encode($data,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES).PHP_EOL);
        out(true,'Spotify history imported.',['added'=>$added,'duplicates'=>$duplicates,'files'=>$filesRead,'invalid'=>$invalid,'totalPlays'=>count($history['processed']),'days'=>count($history['days'])]);
    }catch(Throwable $e){error_log('Spotify history import failed: '.$e->getMessage());out(false,'Import failed while saving history. Check the server error log.');}
    finally{$zip->close();}
}
if($action==='quota_log'){if(empty($_SESSION['authenticated']))out(false,'UNAUTHORIZED');$log=[];if(is_readable(QUOTA_LOG)){$decoded=json_decode(file_get_contents(QUOTA_LOG)?:'[]',true);if(is_array($decoded))$log=$decoded;}$total=count($log);
$log=array_reverse(array_values(array_slice($log,-20)));
out(true,'',['logs'=>$log,'count'=>count($log),'total'=>$total]);}
out(false,'Unknown action.');

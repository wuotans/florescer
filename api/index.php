<?php
declare(strict_types=1);
ini_set('display_errors','0');
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
function respond(int $status, array $data): void {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function fail(int $status, string $message): void { respond($status, ['error'=>$message]); }
set_exception_handler(function (Throwable $e): void { error_log('Florescer: erro interno ' . get_class($e)); fail(500, 'Não foi possível concluir a operação. Tente novamente.'); });
$configPath = getenv('FLORESCER_CONFIG_FILE') ?: __DIR__ . '/config.php';
$cfg = is_file($configPath) ? require $configPath : [];
if (!is_array($cfg)) $cfg = [];
function cfg(string $key, string $default=''): string {
    global $cfg;
    $env = getenv('FLORESCER_' . strtoupper($key));
    return $env !== false ? $env : (string)($cfg[$key] ?? $default);
}
$key = base64_decode(cfg('app_key'), true);
if (!$key || strlen($key)!==32 || !cfg('db_name') || !cfg('db_user') || !cfg('db_password')) fail(503,'Aplicativo ainda não configurado. Consulte o administrador.');
$https = !empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS'])!=='off';
$local = in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1','::1'],true) &&
    filter_var(cfg('allow_insecure_localhost','false'), FILTER_VALIDATE_BOOLEAN);
if (!$https && !$local) fail(403,'Acesso seguro HTTPS obrigatório.');
ini_set('session.use_strict_mode','1');
ini_set('session.use_only_cookies','1');
ini_set('session.gc_maxlifetime','1800');
session_name('FLORESCER_SESSION');
session_set_cookie_params(['lifetime'=>0,'path'=>rtrim(dirname(dirname($_SERVER['SCRIPT_NAME'] ?? '/api/index.php')), '/') . '/', 'secure'=>$https,'httponly'=>true,'samesite'=>'Strict']);
session_start();
if (isset($_SESSION['last_seen']) && time() - (int)$_SESSION['last_seen'] > 1800) {
    $_SESSION=[]; session_regenerate_id(true);
}
$_SESSION['last_seen']=time();
if (empty($_SESSION['csrf'])) $_SESSION['csrf']=bin2hex(random_bytes(32));
$action = (string)($_GET['action'] ?? 'session');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
function input(): array {
    if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')!==0) fail(415,'Formato inválido.');
    if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0)>262144) fail(413,'Registro muito grande.');
    $raw=file_get_contents('php://input',false,null,0,262145);
    if ($raw===false || strlen($raw)>262144) fail(413,'Registro muito grande.');
    $data=json_decode($raw,true,32);
    if (!is_array($data)) fail(400,'Dados inválidos.');
    return $data;
}
function require_csrf(): void {
    if (!hash_equals($_SESSION['csrf'], (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) fail(403,'Sessão expirada. Atualize a página.');
}
function db(): PDO {
    static $pdo=null;
    if ($pdo===null) $pdo=new PDO('mysql:host='.cfg('db_host','localhost').';port='.cfg('db_port','3306').';dbname='.cfg('db_name').';charset=utf8mb4',cfg('db_user'),cfg('db_password'),[
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES=>false, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC
    ]);
    return $pdo;
}
function user_id(): int {
    if (empty($_SESSION['patient_id'])) fail(401,'Entre na sua conta.');
    return (int)$_SESSION['patient_id'];
}
function rate_limit(string $label,int $max): void {
    global $key;
    $hash=hash_hmac('sha256',$label,$key,true);
    $pdo=db();
    $q=$pdo->prepare("INSERT INTO auth_attempts(identity_hash,window_start,attempts) VALUES(?,UTC_TIMESTAMP(),1)
        ON DUPLICATE KEY UPDATE attempts=IF(window_start < UTC_TIMESTAMP() - INTERVAL 15 MINUTE,1,attempts+1),
        window_start=IF(window_start < UTC_TIMESTAMP() - INTERVAL 15 MINUTE,UTC_TIMESTAMP(),window_start)");
    $q->execute([$hash]);
    $q=$pdo->prepare('SELECT attempts FROM auth_attempts WHERE identity_hash=?');
    $q->execute([$hash]);
    if ((int)$q->fetchColumn()>$max) fail(429,'Muitas tentativas. Aguarde 15 minutos.');
    if (random_int(1,100)===1) $pdo->exec('DELETE FROM auth_attempts WHERE window_start < UTC_TIMESTAMP() - INTERVAL 1 DAY');
}
function email_value(array $data): string {
    $email=strtolower(trim((string)($data['email']??'')));
    if (strlen($email)>254 || !filter_var($email,FILTER_VALIDATE_EMAIL)) fail(400,'Informe um e-mail válido.');
    return $email;
}
function encrypt_state(array $state,int $id): string {
    global $key;
    $nonce=random_bytes(12); $tag='';
    $cipher=openssl_encrypt(json_encode($state,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),'aes-256-gcm',$key,OPENSSL_RAW_DATA,$nonce,$tag,'florescer:'.$id,16);
    if ($cipher===false) throw new RuntimeException('Encryption failed');
    return $nonce.$tag.$cipher;
}
function decrypt_state(string $blob,int $id): array {
    global $key;
    if (strlen($blob)<28) throw new RuntimeException('Invalid ciphertext');
    $plain=openssl_decrypt(substr($blob,28),'aes-256-gcm',$key,OPENSSL_RAW_DATA,substr($blob,0,12),substr($blob,12,16),'florescer:'.$id);
    if ($plain===false) throw new RuntimeException('Decryption failed');
    return json_decode($plain,true,32,JSON_THROW_ON_ERROR);
}
function new_state(): array {return ['name'=>'','stage'=>0,'journeyStart'=>'','stageStart'=>'','events'=>[],'meds'=>[],'notes'=>[],'moods'=>(object)[],'skipped'=>[]];}
function string_field($v,int $max): bool {return is_string($v)&&strlen($v)<=$max;}
function date_field($v,bool $optional=true): bool {
    if ($optional && $v==='') return true;
    return is_string($v)&&preg_match('/^\d{4}-\d{2}-\d{2}$/D',$v) && checkdate((int)substr($v,5,2),(int)substr($v,8,2),(int)substr($v,0,4));
}
function id_field($v): bool {return is_string($v)&&preg_match('/^[A-Za-z0-9_-]{1,64}$/D',$v);}
function time_field($v): bool {return is_string($v)&&($v===''||preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D',$v));}
function list_field($v,int $max): bool {return is_array($v)&&array_is_list($v)&&count($v)<=$max;}
function validate_state($s): array {
    if (!is_array($s)||!string_field($s['name']??null,160)||!is_int($s['stage']??null)||$s['stage']<0||$s['stage']>7 ||
        !date_field($s['journeyStart']??null)||!date_field($s['stageStart']??null)||!list_field($s['events']??null,500)||
        !list_field($s['meds']??null,100)||!list_field($s['notes']??null,500)||!is_array($s['moods']??null)||count($s['moods'])>1000||
        !list_field($s['skipped']??null,8)) fail(400,'Jornada inválida.');
    foreach ($s['skipped'] as $i) if (!is_int($i)||$i<0||$i>7||$i===$s['stage']) fail(400,'Etapas inválidas.');
    foreach ($s['events'] as $e) if (!is_array($e)||!id_field($e['id']??null)||!string_field($e['title']??null,320)||!date_field($e['date']??null,false)||!time_field($e['time']??null)||!in_array($e['type']??null,['Consulta','Exame','Lembrete','Procedimento'],true)||!is_bool($e['done']??null)) fail(400,'Compromisso inválido.');
    foreach ($s['meds'] as $m) {
        if (!is_array($m)||!id_field($m['id']??null)||!string_field($m['name']??null,240)||!string_field($m['details']??null,400)||!time_field($m['time']??null)||!date_field($m['start']??null)||!date_field($m['end']??null)||!list_field($m['taken']??null,1000)) fail(400,'Medicação inválida.');
        foreach ($m['taken'] as $d) if (!date_field($d,false)) fail(400,'Registro de medicação inválido.');
    }
    foreach ($s['notes'] as $n) if (!is_array($n)||!id_field($n['id']??null)||!date_field($n['date']??null,false)||!string_field($n['text']??null,4000)) fail(400,'Anotação inválida.');
    foreach ($s['moods'] as $d=>$m) if (!date_field($d,false)||!in_array($m,['Tranquila','Bem','Ansiosa','Triste','Cansada'],true)) fail(400,'Sentimento inválido.');
    $s=array_intersect_key($s,new_state()); $s['moods']=(object)$s['moods'];
    return $s;
}
function sign_in(int $id): void {
    session_regenerate_id(true);
    $_SESSION=['patient_id'=>$id,'last_seen'=>time(),'csrf'=>bin2hex(random_bytes(32))];
    respond(200,['authenticated'=>true,'csrf'=>$_SESSION['csrf']]);
}
if ($method==='GET' && $action==='session') respond(200,['authenticated'=>isset($_SESSION['patient_id']),'csrf'=>$_SESSION['csrf'],'registration_enabled'=>filter_var(cfg('allow_registration','true'),FILTER_VALIDATE_BOOLEAN)]);
if ($method==='POST' && $action==='register') {
    require_csrf(); $data=input();
    if (!filter_var(cfg('allow_registration','true'),FILTER_VALIDATE_BOOLEAN)) fail(403,'Cadastro indisponível.');
    $email=email_value($data); $pw=$data['password']??'';
    if (!is_string($pw)||strlen($pw)<12||strlen($pw)>72) fail(400,'Use uma senha de 12 a 72 bytes, preferencialmente uma frase longa.');
    if (($data['acknowledge']??false)!==true) fail(400,'Confirme o uso demonstrativo.');
    rate_limit('register:'.($_SERVER['REMOTE_ADDR']??''),8);
    $pdo=db(); $pdo->beginTransaction();
    try {
        $q=$pdo->prepare('INSERT INTO patients(email,password_hash) VALUES(?,?)'); $q->execute([$email,password_hash($pw,PASSWORD_DEFAULT)]);
        $id=(int)$pdo->lastInsertId();
        $q=$pdo->prepare('INSERT INTO journeys(patient_id,encrypted_state) VALUES(?,?)'); $q->execute([$id,encrypt_state(new_state(),$id)]);
        $pdo->commit();
    } catch(PDOException $e) {
        $pdo->rollBack();
        if ($e->getCode()==='23000') fail(409,'Não foi possível cadastrar. Confira os dados ou tente entrar.');
        throw $e;
    }
    sign_in($id);
}
if ($method==='POST' && $action==='login') {
    require_csrf(); $data=input(); $email=email_value($data); $pw=$data['password']??'';
    if (!is_string($pw)||strlen($pw)>72) fail(401,'E-mail ou senha incorretos.');
    rate_limit('login-ip:'.($_SERVER['REMOTE_ADDR']??''),30); rate_limit('login-email:'.$email,10);
    $q=db()->prepare('SELECT id,password_hash FROM patients WHERE email=?');$q->execute([$email]);$u=$q->fetch();
    $hash=$u?$u['password_hash']:'$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.';
    if (!password_verify($pw,$hash)||!$u) fail(401,'E-mail ou senha incorretos.');
    if (password_needs_rehash($hash,PASSWORD_DEFAULT)) { $q=db()->prepare('UPDATE patients SET password_hash=? WHERE id=?');$q->execute([password_hash($pw,PASSWORD_DEFAULT),$u['id']]); }
    sign_in((int)$u['id']);
}
if ($method==='POST' && $action==='logout') {require_csrf();$_SESSION=[];session_regenerate_id(true);$_SESSION['csrf']=bin2hex(random_bytes(32));respond(200,['authenticated'=>false]);}
if ($action==='state' && $method==='GET') {
    $id=user_id();$q=db()->prepare('SELECT encrypted_state,revision FROM journeys WHERE patient_id=?');$q->execute([$id]);$row=$q->fetch();
    if (!$row) fail(401,'Conta indisponível.');
    $s=decrypt_state($row['encrypted_state'],$id);$s['moods']=(object)$s['moods'];
    respond(200,['state'=>$s,'revision'=>(int)$row['revision']]);
}
if ($action==='state' && $method==='PUT') {
    require_csrf(); $id=user_id(); $data=input();$state=validate_state($data['state']??null);$rev=$data['revision']??null;
    if (!is_int($rev)||$rev<0) fail(400,'Versão inválida.');
    $q=db()->prepare('UPDATE journeys SET encrypted_state=?,revision=revision+1 WHERE patient_id=? AND revision=?');
    $q->execute([encrypt_state($state,$id),$id,$rev]);
    if ($q->rowCount()!==1) fail(409,'A jornada foi alterada em outra sessão. Atualize a página antes de editar novamente.');
    respond(200,['revision'=>$rev+1]);
}
if ($action==='delete-account' && $method==='POST') {
    require_csrf();$id=user_id();$data=input();$pw=$data['password']??'';
    rate_limit('delete:'.$id,5);
    $q=db()->prepare('SELECT password_hash FROM patients WHERE id=?');$q->execute([$id]);$hash=$q->fetchColumn();
    if (!is_string($pw)||strlen($pw)>72||!$hash||!password_verify($pw,$hash)) fail(401,'Senha incorreta.');
    $q=db()->prepare('DELETE FROM patients WHERE id=?');$q->execute([$id]);
    $_SESSION=[];session_regenerate_id(true);respond(200,['deleted'=>true]);
}
fail(404,'Operação não encontrada.');

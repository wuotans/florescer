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
function new_state(): array {return ['name'=>'','planAssigned'=>false,'clinicNote'=>'','stage'=>0,'journeyStart'=>'','stageStart'=>'','events'=>[],'meds'=>[],'notes'=>[],'moods'=>(object)[],'skipped'=>[]];}
function string_field($v,int $max): bool {return is_string($v)&&strlen($v)<=$max;}
function date_field($v,bool $optional=true): bool {
    if ($optional && $v==='') return true;
    return is_string($v)&&preg_match('/^\d{4}-\d{2}-\d{2}$/D',$v) && checkdate((int)substr($v,5,2),(int)substr($v,8,2),(int)substr($v,0,4));
}
function id_field($v): bool {return is_string($v)&&preg_match('/^[A-Za-z0-9_-]{1,64}$/D',$v);}
function time_field($v): bool {return is_string($v)&&($v===''||preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D',$v));}
function list_field($v,int $max): bool {return is_array($v)&&array_is_list($v)&&count($v)<=$max;}
function validate_state($s): array {
    if (!is_array($s)||!is_bool($s['planAssigned']??null)||!string_field($s['clinicNote']??null,4000)||!string_field($s['name']??null,160)||!is_int($s['stage']??null)||$s['stage']<0||$s['stage']>7 ||
        !date_field($s['journeyStart']??null)||!date_field($s['stageStart']??null)||!list_field($s['events']??null,500)||
        !list_field($s['meds']??null,100)||!list_field($s['notes']??null,500)||!is_array($s['moods']??null)||count($s['moods'])>1000||
        !list_field($s['skipped']??null,8)) fail(400,'Jornada inválida.');
    foreach ($s['skipped'] as $i) if (!is_int($i)||$i<0||$i>7||$i===$s['stage']) fail(400,'Etapas inválidas.');
    foreach ($s['events'] as $e) if (!is_array($e)||!id_field($e['id']??null)||!string_field($e['title']??null,320)||!date_field($e['date']??null,false)||!time_field($e['time']??null)||!in_array($e['type']??null,['Consulta','Ultrassom','Exame','Lembrete','Procedimento'],true)||!string_field($e['details']??'',1000)||!is_bool($e['done']??null)) fail(400,'Compromisso inválido.');
    foreach ($s['meds'] as $m) {
        if (!is_array($m)||!id_field($m['id']??null)||!string_field($m['name']??null,240)||!string_field($m['details']??null,400)||!time_field($m['time']??null)||!date_field($m['start']??null)||!date_field($m['end']??null)||!list_field($m['taken']??null,1000)) fail(400,'Medicação inválida.');
        foreach ($m['taken'] as $d) if (!date_field($d,false)) fail(400,'Registro de medicação inválido.');
    }
    foreach ($s['notes'] as $n) if (!is_array($n)||!id_field($n['id']??null)||!date_field($n['date']??null,false)||!string_field($n['text']??null,4000)) fail(400,'Anotação inválida.');
    foreach ($s['moods'] as $d=>$m) if (!date_field($d,false)||!in_array($m,['Tranquila','Bem','Ansiosa','Triste','Cansada'],true)) fail(400,'Sentimento inválido.');
    $s['events']=array_map(fn($e)=>array_intersect_key($e,array_flip(['id','title','date','time','type','details','done'])),$s['events']);
    $s['meds']=array_map(fn($m)=>array_intersect_key($m,array_flip(['id','name','details','time','start','end','taken'])),$s['meds']);
    foreach (['events','meds','notes'] as $collection) if (count(array_unique(array_column($s[$collection],'id')))!==count($s[$collection])) fail(400,'Identificadores repetidos.');
    $s=array_intersect_key($s,new_state()); $s['moods']=(object)$s['moods'];
    return $s;
}
function account(): array {
    $id=user_id();
    $q=db()->prepare('SELECT p.id,p.role,p.clinic_id,p.must_change_password,p.email,c.name AS clinic_name FROM patients p LEFT JOIN clinics c ON c.id=p.clinic_id WHERE p.id=?');
    $q->execute([$id]);$row=$q->fetch();
    if (!$row) fail(401,'Conta indisponível.');
    return $row;
}
function access_role(string $role): array {
    $u=account();
    if ((int)$u['must_change_password']===1) fail(403,'Altere a senha temporária antes de continuar.');
    if ($u['role']!==$role || ($role==='clinic' && !$u['clinic_id'])) fail(403,'Acesso não autorizado.');
    return $u;
}
function session_info(): array {
    if (!isset($_SESSION['patient_id'])) return ['authenticated'=>false,'csrf'=>$_SESSION['csrf'],'registration_enabled'=>false];
    $u=account();
    return ['authenticated'=>true,'csrf'=>$_SESSION['csrf'],'registration_enabled'=>false,'role'=>$u['role'],'must_change_password'=>(bool)$u['must_change_password'],'clinic_name'=>$u['clinic_name']];
}
function sign_in(int $id): void {
    session_regenerate_id(true);
    $_SESSION=['patient_id'=>$id,'last_seen'=>time(),'csrf'=>bin2hex(random_bytes(32))];
    respond(200,session_info());
}
function load_journey(int $id): array {
    $q=db()->prepare('SELECT encrypted_state,revision FROM journeys WHERE patient_id=?');$q->execute([$id]);$row=$q->fetch();
    if (!$row) fail(404,'Jornada indisponível.');
    $s=array_replace(new_state(),decrypt_state($row['encrypted_state'],$id));
    $s['moods']=(object)$s['moods'];
    return ['state'=>$s,'revision'=>(int)$row['revision']];
}
function save_journey(int $id,array $s,int $rev): void {
    $q=db()->prepare('UPDATE journeys SET encrypted_state=?,revision=revision+1 WHERE patient_id=? AND revision=?');
    $q->execute([encrypt_state($s,$id),$id,$rev]);
    if ($q->rowCount()!==1) fail(409,'A jornada mudou. Atualize a página antes de editar novamente.');
}
function check_revision(array $data,array $current): int {
    $rev=$data['revision']??null;
    if (!is_int($rev)||$rev<0) fail(400,'Versão inválida.');
    if ($rev!==$current['revision']) fail(409,'A jornada mudou. Atualize a página antes de editar novamente.');
    return $rev;
}
function clinic_patient(array $staff): int {
    $id=filter_var($_GET['patient_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if (!$id) fail(400,'Paciente inválida.');
    $q=db()->prepare("SELECT id FROM patients WHERE id=? AND clinic_id=? AND role='patient'");
    $q->execute([$id,$staff['clinic_id']]);
    if (!$q->fetchColumn()) fail(404,'Paciente indisponível.');
    return (int)$id;
}
function plan_only(array $s): array {
    return array_intersect_key($s,array_flip(['name','planAssigned','clinicNote','stage','journeyStart','stageStart','skipped','events','meds']));
}
function patient_plan(array $s): array {
    // Compara o plano sem as confirmações individuais da paciente.
    $plan=plan_only($s);unset($plan['name']);
    foreach ($plan['events'] as &$e) unset($e['done']);unset($e);
    foreach ($plan['meds'] as &$m) unset($m['taken']);unset($m);
    return $plan;
}
function safe_password($p): bool {return is_string($p)&&strlen($p)>=12&&strlen($p)<=72;}
if ($method==='GET' && $action==='session') respond(200,session_info());
if ($method==='POST' && $action==='register') fail(403,'A clínica é responsável pelo cadastro das pacientes.');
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
if ($action==='change-password' && $method==='POST') {
    require_csrf();$u=account();$d=input();$old=$d['current_password']??'';$new=$d['new_password']??'';
    rate_limit('change-password:'.$u['id'],10);
    if (!safe_password($new)||$new===$old) fail(400,'Escolha uma senha nova de 12 a 72 bytes.');
    $q=db()->prepare('SELECT password_hash FROM patients WHERE id=?');$q->execute([$u['id']]);
    if (!is_string($old)||strlen($old)>72||!password_verify($old,(string)$q->fetchColumn())) fail(401,'Senha atual incorreta.');
    $q=db()->prepare('UPDATE patients SET password_hash=?,must_change_password=0 WHERE id=?');
    $q->execute([password_hash($new,PASSWORD_DEFAULT),$u['id']]);sign_in((int)$u['id']);
}
if ($action==='state' && $method==='GET') {
    $u=access_role('patient');respond(200,load_journey((int)$u['id']));
}
if ($action==='state' && $method==='PUT') {
    require_csrf();$u=access_role('patient');$id=(int)$u['id'];$data=input();
    $current=load_journey($id);$rev=check_revision($data,$current);$s=validate_state($data['state']??null);
    if (patient_plan($s)!=patient_plan($current['state'])) fail(403,'Somente a clínica pode alterar etapas, medicações e compromissos.');
    // Use o plano atual do servidor e aceite somente os dados pessoais e confirmações.
    $merged=$current['state'];
    foreach (['name','notes','moods'] as $k) $merged[$k]=$s[$k];
    foreach ($merged['events'] as $i=>&$event) $event['done']=$s['events'][$i]['done'];unset($event);
    foreach ($merged['meds'] as $i=>&$med) $med['taken']=$s['meds'][$i]['taken'];unset($med);
    save_journey($id,$merged,$rev);respond(200,['revision'=>$rev+1]);
}
if ($action==='clinic-patients' && $method==='GET') {
    $staff=access_role('clinic');
    $q=db()->prepare("SELECT p.id,p.email,p.must_change_password,j.encrypted_state FROM patients p JOIN journeys j ON j.patient_id=p.id WHERE p.clinic_id=? AND p.role='patient' ORDER BY p.id DESC LIMIT 500");
    $q->execute([$staff['clinic_id']]);$list=[];
    foreach ($q as $row) {
        $s=array_replace(new_state(),decrypt_state($row['encrypted_state'],(int)$row['id']));
        $list[]=['id'=>(int)$row['id'],'email'=>$row['email'],'name'=>$s['name'],'stage'=>$s['stage'],'planAssigned'=>$s['planAssigned'],'must_change_password'=>(bool)$row['must_change_password']];
    }
    respond(200,['patients'=>$list]);
}
if ($action==='clinic-create-patient' && $method==='POST') {
    require_csrf();$staff=access_role('clinic');$d=input();$email=email_value($d);$name=trim((string)($d['name']??''));
    if (!string_field($name,160)||$name==='') fail(400,'Informe o nome da paciente.');
    rate_limit('clinic-create:'.$staff['id'],100);
    $pw=bin2hex(random_bytes(12));$pdo=db();$pdo->beginTransaction();
    try {
        $q=$pdo->prepare("INSERT INTO patients(email,password_hash,role,clinic_id,must_change_password) VALUES(?,?,'patient',?,1)");
        $q->execute([$email,password_hash($pw,PASSWORD_DEFAULT),$staff['clinic_id']]);$id=(int)$pdo->lastInsertId();
        $s=new_state();$s['name']=$name;
        $q=$pdo->prepare('INSERT INTO journeys(patient_id,encrypted_state) VALUES(?,?)');$q->execute([$id,encrypt_state($s,$id)]);
        $pdo->commit();
    } catch(PDOException $e) {$pdo->rollBack();if ($e->getCode()==='23000') fail(409,'Não foi possível cadastrar. Confira o e-mail.');throw $e;}
    respond(201,['id'=>$id,'temporary_password'=>$pw]);
}
if ($action==='clinic-plan' && $method==='GET') {
    $staff=access_role('clinic');$id=clinic_patient($staff);$row=load_journey($id);
    respond(200,['plan'=>plan_only($row['state']),'revision'=>$row['revision']]);
}
if ($action==='clinic-plan' && $method==='PUT') {
    require_csrf();$staff=access_role('clinic');$id=clinic_patient($staff);$d=input();
    $current=load_journey($id);$rev=check_revision($d,$current);$plan=$d['plan']??null;
    if (!is_array($plan)) fail(400,'Plano inválido.');
    $s=$current['state'];$next=array_replace($s,array_intersect_key($plan,plan_only($s)));
    // A validação usa array para o mapa de sentimentos.
    $next['moods']=(array)$s['moods'];$next['notes']=$s['notes'];$next['name']=$s['name'];
    $next=validate_state($next);
    if (!$next['planAssigned']||!$next['journeyStart']||!$next['stageStart']) fail(400,'Informe as datas de início do tratamento e da etapa para publicar.');
    if ($next['stageStart']<$next['journeyStart']) fail(400,'A etapa não pode começar antes do tratamento.');
    foreach ($next['events'] as $e) if (trim($e['title'])===''||$e['time']==='') fail(400,'Informe título, data e horário do compromisso.');
    foreach ($next['meds'] as $m) if (trim($m['name'])===''||trim($m['details'])===''||$m['start']===''||$m['time']===''||($m['end']!==''&&$m['end']<$m['start'])) fail(400,'Confira a medicação, orientação, datas e horário.');
    // A clínica não edita as confirmações pessoais. Preservar somente itens idênticos.
    $oldEvents=array_column($s['events'],null,'id');$oldMeds=array_column($s['meds'],null,'id');
    foreach ($next['events'] as &$e) {
        $old=$oldEvents[$e['id']]??[];$oldDone=$old['done']??false;unset($old['done'],$e['done']);
        $e['done']=$old==$e?$oldDone:false;
    }unset($e);
    foreach ($next['meds'] as &$m) {
        $old=$oldMeds[$m['id']]??[];$taken=$old['taken']??[];unset($old['taken'],$m['taken']);
        $m['taken']=$old==$m?$taken:[];
    }unset($m);
    save_journey($id,$next,$rev);respond(200,['revision'=>$rev+1]);
}
if ($action==='delete-account' && $method==='POST') {
    require_csrf();access_role('patient');fail(403,'Para solicitar a exclusão da conta e dos registros, entre em contato com a clínica.');
}
fail(404,'Operação não encontrada.');

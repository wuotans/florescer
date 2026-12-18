<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
if ($argc!==3) {fwrite(STDERR,"Uso: php tools/create-clinic.php 'Nome da clínica' email@clinica.com\n");exit(1);}
$name=trim($argv[1]);$email=strtolower(trim($argv[2]));
if ($name===''||strlen($name)>160||!filter_var($email,FILTER_VALIDATE_EMAIL)||strlen($email)>254) {fwrite(STDERR,"Dados inválidos.\n");exit(1);}
$configPath=getenv('FLORESCER_CONFIG_FILE')?:dirname(__DIR__).'/api/config.php';
$config=is_file($configPath)?require $configPath:[];
function setting(string $key,string $default=''): string {global $config;$value=getenv('FLORESCER_'.strtoupper($key));return $value!==false?$value:(string)($config[$key]??$default);}
try {
    $pdo=new PDO('mysql:host='.setting('db_host','localhost').';port='.setting('db_port','3306').';dbname='.setting('db_name').';charset=utf8mb4',setting('db_user'),setting('db_password'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
    $password=bin2hex(random_bytes(12));
    $pdo->beginTransaction();
    $stmt=$pdo->prepare('INSERT INTO clinics(name) VALUES(?)');$stmt->execute([$name]);$id=(int)$pdo->lastInsertId();
    $stmt=$pdo->prepare("INSERT INTO patients(email,password_hash,role,clinic_id,must_change_password) VALUES(?,?,'clinic',?,1)");
    $stmt->execute([$email,password_hash($password,PASSWORD_DEFAULT),$id]);$pdo->commit();
    fwrite(STDOUT,"Clínica cadastrada. E-mail: ".$email."\nSenha temporária (exibida uma vez): ".$password."\nTroque no primeiro acesso.\n");
} catch(Throwable $e) {if(isset($pdo)&&$pdo->inTransaction())$pdo->rollBack();fwrite(STDERR,"Falha ao cadastrar. Confira a configuração e se o e-mail já existe.\n");exit(1);}

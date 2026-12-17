<?php
require_once dirname(__DIR__).'/bootstrap.php';
start_session();
if($_SERVER['REQUEST_METHOD']!=='POST')json_response(405,['error'=>'Método não permitido.']);
require_csrf();
$d=request_json();$login=mb_substr(trim((string)($d['username']??'')),0,254);$password=(string)($d['password']??'');
if($login===''||$password===''||strlen($password)>1024)json_response(400,['error'=>'Informe usuário e senha.']);
$pdo=db();$s=$pdo->prepare('SELECT user_id,username,email,full_name,password_hash,role,is_active,locked_until FROM users WHERE username=? OR email=? LIMIT 1');$s->execute([$login,$login]);$u=$s->fetch();
$ipHash=hash('sha256',(string)($_SERVER['REMOTE_ADDR']??'unknown'));$rate=$pdo->prepare('SELECT COALESCE(SUM(CASE WHEN ip_hash=? THEN 1 ELSE 0 END),0) AS by_ip,COALESCE(SUM(CASE WHEN username_submitted=? THEN 1 ELSE 0 END),0) AS by_name FROM login_attempts WHERE attempted_at>=NOW()-INTERVAL \'15 minutes\'');$rate->execute([$ipHash,$login]);$limits=$rate->fetch();if((int)($limits['by_ip']??0)>=30||(int)($limits['by_name']??0)>=10)json_response(429,['error'=>'Muitas tentativas. Aguarde alguns minutos e tente novamente.']);
$locked=$u&&!empty($u['locked_until'])&&strtotime($u['locked_until'])>time();
$ok=$u&&(int)$u['is_active']===1&&!$locked&&password_verify($password,(string)$u['password_hash']);
$pdo->prepare('INSERT INTO login_attempts(username_submitted,ip_hash,was_successful) VALUES(?,?,?)')->execute([$login,$ipHash,$ok?1:0]);
if(!$ok){if($u)$pdo->prepare('UPDATE users SET failed_login_count=failed_login_count+1,locked_until=CASE WHEN failed_login_count+1>=5 THEN NOW()+INTERVAL \'15 minutes\' ELSE locked_until END WHERE user_id=?')->execute([(int)$u['user_id']]);usleep(random_int(150000,350000));json_response(401,['error'=>'Usuário ou senha inválidos.']);}
$pdo->prepare('UPDATE users SET failed_login_count=0,locked_until=NULL,last_login_at=NOW() WHERE user_id=?')->execute([(int)$u['user_id']]);session_regenerate_id(true);$_SESSION['user_id']=(int)$u['user_id'];$_SESSION['role']=(string)$u['role'];$_SESSION['csrf']=bin2hex(random_bytes(32));$sess=$pdo->prepare('INSERT INTO user_sessions(user_id,session_token_hash,csrf_token_hash,expires_at) VALUES(?,?,?,NOW()+INTERVAL \'30 minutes\') RETURNING session_id');$sess->execute([(int)$u['user_id'],hash('sha256',session_id()),hash('sha256',$_SESSION['csrf'])]);$_SESSION['db_session_id']=(int)$sess->fetchColumn();audit($pdo,(int)$u['user_id'],'auth.login','user',(string)$u['user_id']);
json_response(200,['user'=>['id'=>(int)$u['user_id'],'name'=>$u['full_name'],'role'=>$u['role']],'csrf'=>$_SESSION['csrf']]);

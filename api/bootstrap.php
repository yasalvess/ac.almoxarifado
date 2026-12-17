<?php
declare(strict_types=1);
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store');
date_default_timezone_set(getenv('APP_TIMEZONE')?:'America/Sao_Paulo');
// Atrás de proxy confiável (Vercel), o IP real do usuário vem em x-real-ip/x-forwarded-for (o proxy sobrescreve o valor do cliente).
if(getenv('VERCEL')||filter_var(getenv('APP_TRUST_PROXY')?:'0',FILTER_VALIDATE_BOOLEAN)){$fwd=(string)($_SERVER['HTTP_X_REAL_IP']??explode(',',(string)($_SERVER['HTTP_X_FORWARDED_FOR']??''))[0]);$fwd=trim($fwd);if(filter_var($fwd,FILTER_VALIDATE_IP))$_SERVER['REMOTE_ADDR']=$fwd;}
function json_response(int $status, array $body): never { http_response_code($status); header('Content-Type: application/json; charset=utf-8'); echo json_encode($body, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES); exit; }
function db(): PDO {
    static $pdo; if ($pdo instanceof PDO) return $pdo;
    // PostgreSQL. No Supabase, use DATABASE_URL (string de conexão do pooler) ou as variáveis DB_*.
    $url=getenv('DATABASE_URL')?:(getenv('DB_URL')?:'');
    $u=$url!==''?parse_url($url):[];
    if($url!==''&&$u===false){error_log('DATABASE_URL inválida');json_response(503,['error'=>'Banco de dados temporariamente indisponível.']);}
    $host=$u['host']??(getenv('DB_HOST')?:'db'); $port=(string)($u['port']??(getenv('DB_PORT')?:'5432'));
    $name=isset($u['path'])&&trim($u['path'],'/')!==''?rawurldecode(trim($u['path'],'/')):(getenv('DB_NAME')?:'gestao_almoxarifado_cks');
    $user=isset($u['user'])?rawurldecode($u['user']):(getenv('DB_USER')?:'almox_app');
    $password=isset($u['pass'])?rawurldecode($u['pass']):(getenv('DB_PASSWORD')?:'');
    $pf=getenv('DB_PASSWORD_FILE')?:'/run/secrets/db_password';
    if(!isset($u['pass'])&&is_readable($pf)) $password=trim((string)file_get_contents($pf));
    parse_str((string)($u['query']??''),$q);
    $sslmode=(string)($q['sslmode']??(filter_var(getenv('DB_SSL')?:'0',FILTER_VALIDATE_BOOLEAN)?'require':'prefer'));
    $dsn="pgsql:host=$host;port=$port;dbname=$name;sslmode=$sslmode;application_name=cga";
    // DB_SSL_CA: caminho ou conteúdo PEM do certificado do provedor -> valida o servidor (verify-full)
    $ca=getenv('DB_SSL_CA')?:'';
    if($ca!==''){
        if(str_contains($ca,'BEGIN CERTIFICATE')){$f=rtrim(sys_get_temp_dir(),'/').'/cga-db-ca-'.substr(hash('sha256',$ca),0,16).'.pem';if(!is_file($f))file_put_contents($f,str_replace('\n',"\n",$ca));$ca=$f;}
        $dsn="pgsql:host=$host;port=$port;dbname=$name;sslmode=verify-full;sslrootcert=$ca;application_name=cga";
    }
    // Prepares emulados: compatível com o pooler do Supabase em modo transação (porta 6543).
    $opts=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>true,PDO::ATTR_STRINGIFY_FETCHES=>false];
    try { $pdo=new PDO($dsn,$user,$password,$opts); return $pdo; }
    catch(Throwable $e){error_log('PostgreSQL connection failed: '.$e->getMessage());json_response(503,['error'=>'Banco de dados temporariamente indisponível.']);}
}
/** Converte timestamp do banco (UTC) para o fuso da aplicação. */
function cga_local(?string $ts,string $fmt='Y-m-d H:i:s'): ?string { if($ts===null||$ts==='')return null; try{return (new DateTimeImmutable($ts))->setTimezone(new DateTimeZone(date_default_timezone_get()))->format($fmt);}catch(Throwable $e){return substr($ts,0,19);} }
function start_session(): void {
    if(session_status()===PHP_SESSION_ACTIVE)return;
    $secure=filter_var(getenv('APP_HTTPS_ONLY')?:'1',FILTER_VALIDATE_BOOLEAN);
    session_name($secure?'__Host-CKSSESSID':'CKSSESSID'); session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>$secure,'httponly'=>true,'samesite'=>'Strict']);
    ini_set('session.use_strict_mode','1');ini_set('session.use_only_cookies','1');ini_set('session.gc_maxlifetime','1800');
    // Em ambiente sem disco compartilhado (Vercel, várias instâncias) a sessão PHP fica no banco.
    $store=getenv('APP_SESSION_STORE')?:(getenv('VERCEL')?'db':'files');
    if($store==='db')session_set_save_handler(new CgaDbSessionHandler(),true);
    session_start();
}
function csrf_token(): string {start_session();if(empty($_SESSION['csrf']))$_SESSION['csrf']=bin2hex(random_bytes(32));return $_SESSION['csrf'];}
function require_csrf(): void {start_session();$t=$_SERVER['HTTP_X_CSRF_TOKEN']??'';if(!is_string($t)||empty($_SESSION['csrf'])||!hash_equals($_SESSION['csrf'],$t))json_response(403,['error'=>'Token de segurança inválido. Atualize a página e tente novamente.']);}
function require_user(): array {start_session();if(empty($_SESSION['user_id'])||empty($_SESSION['db_session_id']))json_response(401,['error'=>'Faça login para continuar.']);if(!empty($_SESSION['last_activity'])&&time()-(int)$_SESSION['last_activity']>1800){$_SESSION=[];session_destroy();json_response(401,['error'=>'Sessão expirada. Entre novamente.']);}$pdo=db();$hash=hash('sha256',session_id());$s=$pdo->prepare('SELECT s.session_id,u.role FROM user_sessions s JOIN users u ON u.user_id=s.user_id WHERE s.session_id=? AND s.user_id=? AND s.session_token_hash=? AND s.revoked_at IS NULL AND s.expires_at>NOW() AND u.is_active=1');$s->execute([(int)$_SESSION['db_session_id'],(int)$_SESSION['user_id'],$hash]);$row=$s->fetch();if(!$row){$_SESSION=[];session_destroy();json_response(401,['error'=>'Sessão expirada. Entre novamente.']);}$pdo->prepare('UPDATE user_sessions SET last_seen_at=NOW(),expires_at=NOW()+INTERVAL \'30 minutes\' WHERE session_id=?')->execute([(int)$_SESSION['db_session_id']]);$_SESSION['last_activity']=time();$_SESSION['role']=(string)$row['role'];return ['id'=>(int)$_SESSION['user_id'],'role'=>(string)$row['role']];}
function require_admin(): array {$u=require_user();if($u['role']!=='admin')json_response(403,['error'=>'Seu perfil não pode alterar o estoque.']);require_csrf();return $u;}
function request_json(): array {$d=json_decode((string)file_get_contents('php://input'),true);if(!is_array($d))json_response(400,['error'=>'Corpo JSON inválido.']);return $d;}
function audit(PDO $pdo,?int $uid,string $action,string $type,?string $id,?array $details=null):void{$s=$pdo->prepare('INSERT INTO audit_log(user_id,action,entity_type,entity_id,details) VALUES(?,?,?,?,?)');$s->execute([$uid,$action,$type,$id,$details?json_encode($details,JSON_UNESCAPED_UNICODE):null]);}

// CGA - Controle e Gestão de Almoxarifado: referências compartilhadas pela API
const CGA_GROUP_CODES=['01','02','03','04','05','06','07','09','10','11','12','13','14','15','16'];
const CGA_PROJECTS=['canaa'=>'pde-sul','curionopolis'=>'pde-nordeste'];
const CGA_DEFAULT_REFERENCE_DATE='2026-12-05';
/** Data de referência (base do "dias parado") por projeto: data mais recente da última planilha importada. */
function cga_reference_dates(PDO $pdo): array {
    $out=[];foreach(CGA_PROJECTS as $slug=>$key)$out[$slug]=CGA_DEFAULT_REFERENCE_DATE;
    try{$rows=$pdo->query('SELECT p.project_key,MAX(b.reference_date) AS ref FROM import_batches b JOIN projects p ON p.project_id=b.project_id GROUP BY p.project_key')->fetchAll();}
    catch(Throwable $e){return $out;} // tabela ainda não migrada
    $slugs=array_flip(CGA_PROJECTS);foreach($rows as $r){if(isset($slugs[$r['project_key']])&&$r['ref']&&$r['ref']>$out[$slugs[$r['project_key']]])$out[$slugs[$r['project_key']]]=$r['ref'];}
    return $out;
}

/** Sessões PHP gravadas na tabela php_sessions (necessário quando cada requisição pode cair numa instância diferente). */
final class CgaDbSessionHandler implements SessionHandlerInterface, SessionUpdateTimestampHandlerInterface {
    public function open(string $path, string $name): bool { return true; }
    public function close(): bool { return true; }
    public function read(string $id): string|false { $s=db()->prepare('SELECT data FROM php_sessions WHERE id=? AND expires_at>NOW()'); $s->execute([$id]); $d=$s->fetchColumn(); return $d===false?'':(string)$d; }
    public function write(string $id, string $data): bool { db()->prepare("INSERT INTO php_sessions(id,data,expires_at) VALUES(?,?,NOW()+INTERVAL '2 hours') ON CONFLICT (id) DO UPDATE SET data=EXCLUDED.data,expires_at=EXCLUDED.expires_at")->execute([$id,$data]); return true; }
    public function destroy(string $id): bool { db()->prepare('DELETE FROM php_sessions WHERE id=?')->execute([$id]); return true; }
    public function gc(int $max): int|false { $s=db()->prepare('DELETE FROM php_sessions WHERE expires_at<NOW()'); $s->execute(); return $s->rowCount(); }
    public function validateId(string $id): bool { $s=db()->prepare('SELECT 1 FROM php_sessions WHERE id=? AND expires_at>NOW()'); $s->execute([$id]); return (bool)$s->fetchColumn(); }
    public function updateTimestamp(string $id, string $data): bool { db()->prepare("UPDATE php_sessions SET expires_at=NOW()+INTERVAL '2 hours' WHERE id=?")->execute([$id]); return true; }
}

<?php
declare(strict_types=1);
require_once __DIR__.'/../api/bootstrap.php';
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
function ask(string $label): string {fwrite(STDOUT,$label);return trim((string)fgets(STDIN));}
function ask_secret(): string {
    fwrite(STDOUT,'Senha (entrada oculta): ');
    $canHide=(PHP_OS_FAMILY!=='Windows'&&function_exists('shell_exec'));
    if($canHide)shell_exec('stty -echo');
    $value=trim((string)fgets(STDIN));
    if($canHide){shell_exec('stty echo');fwrite(STDOUT,"\n");}
    return $value;
}
$username=ask('Usuário: ');$email=ask('E-mail: ');$name=ask('Nome completo: ');$role=ask('Perfil (admin/viewer): ');
if(!in_array($role,['admin','viewer'],true)||!filter_var($email,FILTER_VALIDATE_EMAIL)||$username===''||$name===''){fwrite(STDERR,"Dados inválidos.\n");exit(2);}
$password=ask_secret();if(strlen($password)<12){fwrite(STDERR,"Use uma senha com pelo menos 12 caracteres.\n");exit(2);}
$pdo=db();$hash=password_hash($password,PASSWORD_DEFAULT);$s=$pdo->prepare('INSERT INTO users(username,email,full_name,password_hash,role,password_changed_at) VALUES(?,?,?,?,?,NOW())');
try{$s->execute([$username,$email,$name,$hash,$role]);fwrite(STDOUT,"Usuário criado com perfil {$role}.\n");}
catch(Throwable $e){fwrite(STDERR,"Não foi possível criar o usuário. Verifique se o usuário ou e-mail já existe.\n");exit(1);}

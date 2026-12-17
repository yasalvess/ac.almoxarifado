<?php
declare(strict_types=1);
/**
 * CGA - Importação de planilha.
 *   POST ?action=preview  (multipart: file, project)  -> analisa sem gravar e guarda a planilha lida na sessão
 *   POST ?action=commit   (JSON: token, project, zeroMissing, allowOlder) -> grava numa transação
 *   GET  ?action=history  -> últimas importações
 * Somente perfil admin com token CSRF pode analisar/gravar.
 */
require_once __DIR__.'/bootstrap.php';
require_once __DIR__.'/import_lib.php';
@set_time_limit(300);
$action=(string)($_GET['action']??'');
$method=$_SERVER['REQUEST_METHOD'];
const CGA_MAX_UPLOAD=32*1024*1024;

if($method==='GET'&&$action==='history'){
    require_user();
    try{
        $rows=db()->query('SELECT b.batch_id,b.file_name,b.reference_date,b.created_at,b.summary,p.project_key,u.full_name FROM import_batches b JOIN projects p ON p.project_id=b.project_id LEFT JOIN users u ON u.user_id=b.created_by ORDER BY b.batch_id DESC LIMIT 15')->fetchAll();
    }catch(Throwable $e){json_response(200,['history'=>[]]);}
    $slugs=array_flip(CGA_PROJECTS);
    json_response(200,['history'=>array_map(fn($r)=>['batch'=>(int)$r['batch_id'],'file'=>$r['file_name'],'project'=>$slugs[$r['project_key']]??$r['project_key'],'reference'=>$r['reference_date'],'at'=>cga_local($r['created_at']),'by'=>$r['full_name'],'summary'=>$r['summary']?json_decode($r['summary'],true):null],$rows)]);
}

if($method!=='POST')json_response(405,['error'=>'Método não permitido.']);
$admin=require_admin();

if($action==='preview'){
    $f=$_FILES['file']??null;
    if(!$f||!is_array($f)||is_array($f['error']??null))json_response(400,['error'=>'Selecione a planilha (.xlsx).']);
    $err=(int)$f['error'];
    if($err===UPLOAD_ERR_INI_SIZE||$err===UPLOAD_ERR_FORM_SIZE)json_response(413,['error'=>'A planilha excede o tamanho máximo permitido (32 MB).']);
    if($err!==UPLOAD_ERR_OK||!is_uploaded_file((string)$f['tmp_name']))json_response(400,['error'=>'Falha no envio do arquivo. Tente novamente.']);
    if((int)$f['size']>CGA_MAX_UPLOAD)json_response(413,['error'=>'A planilha excede o tamanho máximo permitido (32 MB).']);
    $name=basename((string)$f['name']);
    if(!preg_match('/\.xlsx$/i',$name))json_response(415,['error'=>'Envie o arquivo no formato .xlsx (Excel).']);
    $hash=hash_file('sha256',(string)$f['tmp_name']);
    try{$parsed=cga_parse_workbook((string)$f['tmp_name']);}
    catch(InvalidArgumentException $e){json_response(422,['error'=>$e->getMessage()]);}
    catch(Throwable $e){error_log('Import parse failed: '.$e->getMessage());json_response(422,['error'=>'Não foi possível ler a planilha. Confira se é o arquivo de movimentação de estoque no formato padrão.']);}
    $detected=cga_detect_project($parsed);
    $project=(string)($_POST['project']??'');
    if(!isset(CGA_PROJECTS[$project]))$project=$detected??'';
    if($project==='')json_response(422,['error'=>'Não foi possível identificar o projeto pela planilha. Selecione o projeto e analise novamente.','needProject'=>true]);
    try{$summary=cga_import(db(),$parsed,$project,['zeroMissing'=>true],false,$admin['id'],['name'=>$name,'hash'=>$hash]);}
    catch(InvalidArgumentException $e){json_response(422,['error'=>$e->getMessage()]);}
    catch(Throwable $e){error_log('Import preview failed: '.$e->getMessage());json_response(500,['error'=>'Não foi possível analisar a planilha.']);}
    // A planilha lida fica no banco (e não em /tmp) para funcionar com várias instâncias do servidor.
    $token=bin2hex(random_bytes(16));
    $blob=base64_encode(gzcompress(json_encode($parsed,JSON_UNESCAPED_UNICODE|JSON_PRESERVE_ZERO_FRACTION),6));
    try{
        $pdo=db();
        $pdo->prepare("DELETE FROM import_pending WHERE user_id=? OR created_at<NOW()-INTERVAL '2 hours'")->execute([$admin['id']]);
        $pdo->prepare('INSERT INTO import_pending(token,user_id,file_name,file_sha256,payload) VALUES(?,?,?,?,?)')->execute([$token,$admin['id'],mb_substr($name,0,255),$hash,$blob]);
    }catch(Throwable $e){error_log('Import pending save failed: '.$e->getMessage());json_response(500,['error'=>'Não foi possível preparar a importação.']);}
    json_response(200,['token'=>$token,'file'=>$name,'detectedProject'=>$detected,'summary'=>$summary]);
}

if($action==='commit'){
    $d=request_json();
    $token=(string)($d['token']??'');
    $st=db()->prepare("SELECT file_name,file_sha256,payload FROM import_pending WHERE token=? AND user_id=? AND created_at>=NOW()-INTERVAL '1 hour'");
    $st->execute([$token,$admin['id']]);$pending=$st->fetch();
    if(!$pending)json_response(409,['error'=>'A análise expirou ou já foi usada. Selecione a planilha e analise novamente.']);
    $project=(string)($d['project']??'');
    if(!isset(CGA_PROJECTS[$project]))json_response(422,['error'=>'Projeto inválido.']);
    $bin=base64_decode((string)$pending['payload'],true);$raw=$bin!==false?@gzuncompress($bin):false;
    $parsed=$raw!==false?json_decode($raw,true):null;
    if(!is_array($parsed))json_response(409,['error'=>'A análise expirou. Analise a planilha novamente.']);
    $pending=['name'=>$pending['file_name'],'hash'=>$pending['file_sha256']];
    try{
        $summary=cga_import(db(),$parsed,$project,['zeroMissing'=>!empty($d['zeroMissing']),'allowOlder'=>!empty($d['allowOlder'])],true,$admin['id'],['name'=>$pending['name'],'hash'=>$pending['hash']]);
    }catch(InvalidArgumentException $e){json_response(422,['error'=>$e->getMessage()]);}
    catch(Throwable $e){error_log('Import commit failed: '.$e->getMessage());json_response(500,['error'=>str_contains($e->getMessage(),'Outra importação')?$e->getMessage():'Não foi possível concluir a importação. Nenhuma alteração foi gravada.']);}
    db()->prepare('DELETE FROM import_pending WHERE token=?')->execute([$token]);
    json_response(200,['ok'=>true,'summary'=>$summary]);
}

json_response(400,['error'=>'Ação inválida.']);

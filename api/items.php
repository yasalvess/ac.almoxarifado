<?php
require_once __DIR__.'/bootstrap.php';
$user=require_user();$pdo=db();
$groupCodes=CGA_GROUP_CODES;
$groupIndex=array_flip($groupCodes);
$projectKeys=CGA_PROJECTS;
$projectSlugs=array_flip(CGA_PROJECTS);
$method=$_SERVER['REQUEST_METHOD'];
if($method==='GET'){
    $refs=cga_reference_dates($pdo);
    $days=function(?string $dt,string $ref):int{if(!$dt)return 999;return max(0,(int)floor((strtotime($ref.' 00:00:00')-strtotime($dt.' 00:00:00'))/86400));};
    $rows=$pdo->query("SELECT i.*,g.group_code,p.project_key FROM items i JOIN item_groups g ON g.group_id=i.group_id JOIN projects p ON p.project_id=i.project_id ORDER BY CASE WHEN i.source_key ~ '^b[0-9]+$' THEN 0 ELSE 1 END, CASE WHEN i.source_key ~ '^b[0-9]+$' THEN CAST(SUBSTRING(i.source_key FROM 2) AS INTEGER) END, i.item_id")->fetchAll();
    // últimas 8 movimentações de cada item (o histórico completo continua no banco)
    $moves=$pdo->query('SELECT x.source_key,x.movement_type,x.quantity,x.unit_value,x.movement_date,x.cnt FROM (SELECT i.source_key,m.movement_type,m.quantity,m.unit_value,m.movement_date,m.movement_id,ROW_NUMBER() OVER (PARTITION BY m.item_id ORDER BY m.movement_date DESC,m.movement_id DESC) AS rn,COUNT(*) OVER (PARTITION BY m.item_id) AS cnt FROM stock_movements m JOIN items i ON i.item_id=m.item_id) x WHERE x.rn<=8 ORDER BY x.source_key,x.movement_date,x.movement_id')->fetchAll();
    $byKey=[];$count=[];
    foreach($moves as $m){$byKey[$m['source_key']][]=['type'=>$m['movement_type'],'qty'=>(float)$m['quantity'],'unitValue'=>(float)$m['unit_value'],'date'=>$m['movement_date']];$count[$m['source_key']]=(int)$m['cnt'];}
    $base=[];$overrides=[];
    foreach($rows as $r){$key=$r['source_key'];$slug=$projectSlugs[$r['project_key']]??'canaa';$ref=$refs[$slug]??CGA_DEFAULT_REFERENCE_DATE;$g=$groupIndex[$r['group_code']]??0;$dt=$r['last_movement_date'];$orig=$r['original_data']?json_decode($r['original_data'],true):null;
        if($orig!==null&&str_starts_with($key,'b')){$opr=isset($projectKeys[$orig['pr']??''])?$orig['pr']:$slug;$odt=$orig['dt']??null;$osem=(int)!empty($orig['sem']);$base[]=[(string)$orig['n'],(int)$orig['g'],(float)$orig['q'],(float)$orig['v'],$odt?$days($odt,$refs[$opr]??$ref):(isset($orig['d'])?(int)$orig['d']:999),$osem,(!$osem&&$odt)?date('d/m/y',strtotime($odt)):'',$key,$opr,$odt,$r['item_code']];}
        $modified=(bool)$r['is_modified']||$r['deleted_at']!==null||str_starts_with($key,'n');
        if($modified){$o=['n'=>$r['description'],'g'=>$g,'pr'=>$slug,'q'=>(float)$r['quantity'],'v'=>(float)$r['total_value'],'sem'=>(bool)$r['has_no_exit_history'],'modified'=>(bool)$r['is_modified'],'orig'=>$orig!==null];if($r['item_code']!==null)$o['code']=$r['item_code'];if($dt)$o['dt']=$dt;if($r['deleted_at']!==null)$o['del']=true;$overrides[$key]=$o;}
    }
    $last=null;try{$last=$pdo->query("SELECT GREATEST((SELECT MAX(updated_at) FROM items),(SELECT MAX(created_at) FROM import_batches))")->fetchColumn();}catch(Throwable $e){$last=null;}
    json_response(200,['base'=>$base,'overrides'=>(object)$overrides,'movements'=>(object)$byKey,'movementCount'=>(object)$count,'refs'=>$refs,'lastUpdate'=>$last?cga_local((string)$last,'Y-m-d'):null]);
}
if($method==='PUT'){
    $admin=require_admin();$key=(string)($_GET['key']??'');if(!preg_match('/^[bn][a-zA-Z0-9_-]{1,60}$/',$key))json_response(400,['error'=>'Identificador inválido.']);$o=request_json();
    $name=trim((string)($o['n']??''));$qty=filter_var($o['q']??null,FILTER_VALIDATE_FLOAT);$value=filter_var($o['v']??null,FILTER_VALIDATE_FLOAT);$g=(int)($o['g']??-1);$pr=(string)($o['pr']??'canaa');
    if($name===''||mb_strlen($name)>255||$qty===false||$qty<0||$value===false||$value<0||!isset($groupCodes[$g])||!isset($projectKeys[$pr]))json_response(422,['error'=>'Dados do item inválidos.']);
    $pdo->beginTransaction();try{
        $p=$pdo->prepare('SELECT project_id FROM projects WHERE project_key=? AND is_active=1');$p->execute([$projectKeys[$pr]]);$projectId=$p->fetchColumn();$gr=$pdo->prepare('SELECT group_id FROM item_groups WHERE group_code=? AND is_active=1');$gr->execute([$groupCodes[$g]]);$groupId=$gr->fetchColumn();if(!$projectId||!$groupId)throw new InvalidArgumentException('Projeto ou grupo inválido.');
        $find=$pdo->prepare('SELECT * FROM items WHERE source_key=? FOR UPDATE');$find->execute([$key]);$existing=$find->fetch();
        $date=isset($o['dt'])&&$o['dt']!==''?(string)$o['dt']:($existing['last_movement_date']??null);if($date&&!preg_match('/^\d{4}-\d{2}-\d{2}$/',$date))throw new InvalidArgumentException('Data inválida.');$noExit=!empty($o['sem'])?1:0;
        if(!$existing){if(!str_starts_with($key,'n'))throw new InvalidArgumentException('Item inicial não encontrado.');$ins=$pdo->prepare('INSERT INTO items(source_key,project_id,group_id,description,quantity,total_value,last_movement_date,has_no_exit_history,is_modified,created_by,updated_by) VALUES(?,?,?,?,?,?,?,?,1,?,?)');$ins->execute([$key,$projectId,$groupId,$name,$qty,$value,$date,$noExit,$admin['id'],$admin['id']]);$itemId=(int)$pdo->lastInsertId();}
        else{$itemId=(int)$existing['item_id'];$up=$pdo->prepare('UPDATE items SET project_id=?,group_id=?,description=?,quantity=?,total_value=?,last_movement_date=?,has_no_exit_history=?,deleted_at=NULL,deleted_by=NULL,is_modified=1,updated_by=? WHERE item_id=?');$up->execute([$projectId,$groupId,$name,$qty,$value,$date,$noExit,$admin['id'],$itemId]);}
        // somente lançamentos novos (o histórico existente nunca é reenviado nem regravado)
        $incoming=$o['newMovements']??[];if(!is_array($incoming)||count($incoming)>20)throw new InvalidArgumentException('Movimentações inválidas.');$incoming=array_values($incoming);$balance=$existing?(float)$existing['quantity']:0.0;
        for($i=0;$i<count($incoming);$i++){$m=$incoming[$i];$type=($m['type']??'')==='exit'?'exit':'entry';$mq=(float)($m['qty']??0);$uv=(float)($m['unitValue']??0);$md=(string)($m['date']??'');if($mq<=0||$uv<0||!preg_match('/^\d{4}-\d{2}-\d{2}$/',$md))throw new InvalidArgumentException('Movimentação inválida.');if($type==='exit'&&$mq>$balance)throw new InvalidArgumentException('A saída não pode exceder o saldo atual.');$balance+=($type==='entry'?$mq:-$mq);$pdo->prepare('INSERT INTO stock_movements(item_id,movement_type,quantity,unit_value,movement_date,created_by) VALUES(?,?,?,?,?,?)')->execute([$itemId,$type,$mq,$uv,$md,$admin['id']]);}
        if(count($incoming)>0&&abs($balance-(float)$qty)>0.001)throw new InvalidArgumentException('O saldo informado não corresponde às movimentações registradas.');
        audit($pdo,$admin['id'],$existing?'item.updated':'item.created','item',$key);$pdo->commit();json_response(200,['ok'=>true]);
    }catch(Throwable $e){$pdo->rollBack();if($e instanceof InvalidArgumentException)json_response(422,['error'=>$e->getMessage()]);error_log('Item save failed: '.$e->getMessage());json_response(500,['error'=>'Não foi possível salvar o item.']);}
}
if($method==='DELETE'){
    $admin=require_admin();$key=(string)($_GET['key']??'');if(!preg_match('/^[bn][a-zA-Z0-9_-]{1,60}$/',$key))json_response(400,['error'=>'Identificador inválido.']);$pdo->beginTransaction();try{$s=$pdo->prepare('SELECT * FROM items WHERE source_key=? FOR UPDATE');$s->execute([$key]);$item=$s->fetch();if(!$item){$pdo->rollBack();json_response(404,['error'=>'Item não encontrado.']);}
        if(($_GET['action']??'')==='soft-delete'){$pdo->prepare('UPDATE items SET deleted_at=NOW(),deleted_by=?,is_modified=1,updated_by=? WHERE item_id=?')->execute([$admin['id'],$admin['id'],$item['item_id']]);audit($pdo,$admin['id'],'item.soft_deleted','item',$key);$pdo->commit();json_response(200,['ok'=>true]);}
        if($item['original_data']){$o=json_decode($item['original_data'],true);$mc=$pdo->prepare('SELECT COUNT(*) FROM stock_movements WHERE item_id=?');$mc->execute([$item['item_id']]);if((int)$mc->fetchColumn()>(int)($o['mcount']??0))throw new InvalidArgumentException('Não é possível restaurar o original após novas movimentações.');$gcode=$groupCodes[(int)$o['g']]??null;$prkey=$projectKeys[$o['pr']??'canaa']??'pde-sul';$g=$pdo->prepare('SELECT group_id FROM item_groups WHERE group_code=?');$g->execute([$gcode]);$gid=$g->fetchColumn();$p=$pdo->prepare('SELECT project_id FROM projects WHERE project_key=?');$p->execute([$prkey]);$pid=$p->fetchColumn();$dt=!empty($o['dt'])?$o['dt']:null;$pdo->prepare('UPDATE items SET project_id=?,group_id=?,description=?,quantity=?,total_value=?,last_movement_date=?,has_no_exit_history=?,deleted_at=NULL,deleted_by=NULL,is_modified=0,updated_by=? WHERE item_id=?')->execute([$pid,$gid,$o['n'],$o['q'],$o['v'],$dt,!empty($o['sem'])?1:0,$admin['id'],$item['item_id']]);$action='item.restored';}
        else{$pdo->prepare('UPDATE items SET deleted_at=NOW(),deleted_by=?,is_modified=1,updated_by=? WHERE item_id=?')->execute([$admin['id'],$admin['id'],$item['item_id']]);$action='item.soft_deleted';}
        audit($pdo,$admin['id'],$action,'item',$key);$pdo->commit();json_response(200,['ok'=>true]);
    }catch(Throwable $e){$pdo->rollBack();if($e instanceof InvalidArgumentException)json_response(422,['error'=>$e->getMessage()]);error_log('Item delete/restore failed: '.$e->getMessage());json_response(500,['error'=>'Não foi possível concluir a operação.']);}
}
json_response(405,['error'=>'Método não permitido.']);

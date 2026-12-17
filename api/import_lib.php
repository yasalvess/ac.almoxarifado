<?php
declare(strict_types=1);
/**
 * CGA - Importação da planilha "movimentação de estoque" (abas estoque, entradas e saídas).
 *
 * Estratégia anti-duplicidade
 * - Item: identificado pelo código do produto dentro do projeto (UNIQUE project_id+item_code).
 *   Itens antigos sem código são vinculados uma única vez pela descrição, somente quando a
 *   correspondência é inequívoca. Reimportar a mesma planilha não cria itens novos.
 * - Movimentação: cada linha de entrada/saída recebe uma chave de origem
 *   erp:<projeto>:<E|S>:<documento>:<código> gravada em stock_movements.source_ref (UNIQUE).
 *   Linha já existente e igual => ignorada; existente com quantidade/custo/data diferentes =>
 *   atualizada; inexistente => inserida. Linhas idênticas repetidas dentro da mesma planilha
 *   são contadas uma vez.
 * - Planilha: o hash SHA-256 do arquivo identifica o reenvio do mesmo arquivo, e a data mais
 *   recente da planilha impede que um arquivo mais antigo sobrescreva saldos mais novos sem
 *   confirmação explícita.
 * - Saldo: a aba estoque é a posição oficial. Itens do ERP que saíram da aba estoque podem ter
 *   o saldo zerado (opção marcada por padrão), sem apagar o histórico.
 */
require_once __DIR__.'/xlsx_reader.php';

function cga_norm(string $s): string {
    static $map=null;
    if($map===null)$map=['Á'=>'A','À'=>'A','Â'=>'A','Ã'=>'A','Ä'=>'A','á'=>'A','à'=>'A','â'=>'A','ã'=>'A','ä'=>'A','É'=>'E','È'=>'E','Ê'=>'E','Ë'=>'E','é'=>'E','è'=>'E','ê'=>'E','ë'=>'E','Í'=>'I','Ì'=>'I','Î'=>'I','Ï'=>'I','í'=>'I','ì'=>'I','î'=>'I','ï'=>'I','Ó'=>'O','Ò'=>'O','Ô'=>'O','Õ'=>'O','Ö'=>'O','ó'=>'O','ò'=>'O','ô'=>'O','õ'=>'O','ö'=>'O','Ú'=>'U','Ù'=>'U','Û'=>'U','Ü'=>'U','ú'=>'U','ù'=>'U','û'=>'U','ü'=>'U','Ç'=>'C','ç'=>'C','Ñ'=>'N','ñ'=>'N','º'=>'O','ª'=>'A'];
    $s=strtoupper(strtr($s,$map));
    return trim((string)preg_replace('/[^A-Z0-9]+/',' ',$s));
}
/** Normaliza descrição para comparação: maiúsculas, sem acento, espaços simples (mantém pontuação). */
function cga_desc_key(string $s): string {
    $s=mb_strtoupper(trim($s),'UTF-8');
    return (string)preg_replace('/\s+/u',' ',$s);
}
function cga_num(mixed $v): ?float {
    if(is_float($v)||is_int($v))return (float)$v;
    if(!is_string($v))return null;
    $v=trim(str_replace(["\u{00A0}",' ','R$'],'',$v));
    if($v==='')return null;
    if(preg_match('/^-?\d{1,3}(\.\d{3})*(,\d+)?$/',$v)||preg_match('/^-?\d+,\d+$/',$v))$v=str_replace(['.',','],['','.'],$v);
    return is_numeric($v)?(float)$v:null;
}
function cga_date(mixed $v): ?string {
    if(is_float($v)||is_int($v)){
        if($v<1||$v>2958465)return null;
        $d=(new DateTimeImmutable('1899-12-30'))->modify('+'.(int)floor($v).' days');
        return $d->format('Y-m-d');
    }
    if(!is_string($v))return null;
    $v=trim($v);
    if(preg_match('/^(\d{1,2})\/(\d{1,2})\/(\d{2,4})/',$v,$m)){$y=(int)$m[3];if($y<100)$y+=2000;return checkdate((int)$m[2],(int)$m[1],$y)?sprintf('%04d-%02d-%02d',$y,$m[2],$m[1]):null;}
    if(preg_match('/^(\d{4})-(\d{2})-(\d{2})/',$v,$m))return checkdate((int)$m[2],(int)$m[3],(int)$m[1])?"$m[1]-$m[2]-$m[3]":null;
    return null;
}
function cga_code(mixed $v): string {
    if(is_float($v)||is_int($v)){ $s=sprintf('%.0f',$v); return strlen($s)<10?str_pad($s,10,'0',STR_PAD_LEFT):$s; }
    return strtoupper(trim((string)$v));
}
function cga_doc(mixed $v): string {
    $s=is_float($v)?sprintf('%.0f',$v):trim((string)$v);
    $s=preg_replace('/\s+/','',$s);
    $t=ltrim($s,'0');
    return $t===''?'0':$t;
}
function cga_project_from_address(string $addr): ?string {
    $n=cga_norm($addr);
    if(str_contains($n,'CANAA'))return 'canaa';
    if(str_contains($n,'CURIONOPOLIS'))return 'curionopolis';
    return null;
}

/** Localiza colunas pelo nome do cabeçalho (ordem das colunas pode variar). */
function cga_header_map(array $header,array $spec,string $sheetLabel): array {
    $norm=[];foreach($header as $i=>$h){$k=cga_norm((string)$h);if($k!==''&&!isset($norm[$k]))$norm[$k]=$i;}
    $map=[];$missing=[];
    foreach($spec as $field=>[$names,$required]){
        $map[$field]=null;
        foreach($names as $n){if(isset($norm[$n])){$map[$field]=$norm[$n];break;}}
        if($map[$field]===null&&$required)$missing[]=$names[0];
    }
    if($missing)throw new InvalidArgumentException('A aba "'.$sheetLabel.'" não tem a(s) coluna(s): '.implode(', ',$missing).'. Use a planilha no formato padrão (estoque, entradas e saídas).');
    return $map;
}

/** Lê a planilha e devolve dados normalizados (sem acessar o banco). */
function cga_parse_workbook(string $path): array {
    $x=new XlsxReader($path);
    $sheets=[];foreach($x->sheetNames() as $name){$sheets[cga_norm($name)]=$name;}
    $find=function(array $opts)use($sheets){foreach($opts as $o)if(isset($sheets[$o]))return $sheets[$o];return null;};
    $stockSheet=$find(['ESTOQUE','SALDO','SALDOS']);
    $inSheet=$find(['ENTRADAS','ENTRADA']);
    $outSheet=$find(['SAIDAS','SAIDA']);
    if(!$stockSheet)throw new InvalidArgumentException('A planilha precisa ter a aba "estoque". Abas encontradas: '.implode(', ',$x->sheetNames()).'.');
    $warnings=[];
    if(!$inSheet)$warnings[]='Aba "entradas" não encontrada: o histórico de entradas não será atualizado.';
    if(!$outSheet)$warnings[]='Aba "saídas" não encontrada: o histórico de saídas não será atualizado.';

    $out=['stock'=>[],'moves'=>[],'catalog'=>[],'addresses'=>[],'rows'=>['estoque'=>0,'entradas'=>0,'saidas'=>0],'invalid'=>[],'warnings'=>$warnings,'sheets'=>['estoque'=>$stockSheet,'entradas'=>$inSheet,'saidas'=>$outSheet]];

    // estoque
    $spec=['code'=>[['PRODUTO','CODIGO','COD PRODUTO'],true],'desc'=>[['DESCRICAO'],true],'qty'=>[['SALDO ATUAL','SALDO','QUANTIDADE'],true],'value'=>[['SLD ATU','SALDO VALOR','VALOR ATUAL','VALOR TOTAL'],true],'group'=>[['GRUPO'],false]];
    $map=null;
    $x->eachRow($stockSheet,function(array $r,int $n)use(&$map,$spec,&$out,$stockSheet){
        if($map===null){ if(!array_filter($r,fn($v)=>trim((string)$v)!==''))return; $map=cga_header_map($r,$spec,$stockSheet); return; }
        $code=cga_code($r[$map['code']]??'');
        if($code==='')return;
        $out['rows']['estoque']++;
        $qty=cga_num($r[$map['qty']]??null);$val=cga_num($r[$map['value']]??null);$desc=trim((string)($r[$map['desc']]??''));
        if($qty===null||$val===null||$desc===''||$qty<0||$val<0){$out['invalid'][]=['aba'=>'estoque','linha'=>$n,'motivo'=>'saldo, valor ou descrição inválidos (ou negativos)'];return;}
        if(isset($out['stock'][$code])){ // mesmo produto em mais de um armazém/linha: soma
            $out['stock'][$code]['qty']+=$qty;$out['stock'][$code]['value']+=$val;$out['stock'][$code]['lines']++;
        } else $out['stock'][$code]=['desc'=>$desc,'qty'=>$qty,'value'=>$val,'group'=>$map['group']!==null?trim((string)($r[$map['group']]??'')):'','lines'=>1];
        $out['catalog'][$code]=$desc;
    });
    if($map===null)throw new InvalidArgumentException('A aba "'.$stockSheet.'" está vazia.');

    foreach([['E',$inSheet,'ENTRADAS','entradas'],['S',$outSheet,'SAIDAS','saidas']] as [$type,$sheet,$prefix,$label]){
        if(!$sheet)continue;
        $spec=['code'=>[['CODIGO','PRODUTO'],true],'desc'=>[['DESCRICAO'],false],'addr'=>[['ENDERECO'],false],'date'=>[['OPERACAO DATA','DATA OPERACAO','DATA'],true],'arm'=>[['ARM','ARMAZEM'],false],'tes'=>[['TES'],false],'doc'=>[['DOCUMENTO NUMERO','DOCUMENTO','NUMERO DOCUMENTO'],true],'qty'=>[[$prefix.' QUANTIDADE','QUANTIDADE'],true],'cost'=>[[$prefix.' CUSTO TOTAL','CUSTO TOTAL'],true],'cc'=>[['CLI FOR CC PJ OP OU OS'],false]];
        $map=null;
        $x->eachRow($sheet,function(array $r,int $n)use(&$map,$spec,&$out,$type,$sheet,$label){
            if($map===null){ if(!array_filter($r,fn($v)=>trim((string)$v)!==''))return; $map=cga_header_map($r,$spec,$sheet); return; }
            $code=cga_code($r[$map['code']]??'');
            if($code==='')return;
            $out['rows'][$label]++;
            $date=cga_date($r[$map['date']]??null);$qty=cga_num($r[$map['qty']]??null);$cost=cga_num($r[$map['cost']]??null);
            $doc=cga_doc($r[$map['doc']]??'');
            if($date===null||$qty===null||$cost===null||$doc==='0'&&trim((string)($r[$map['doc']]??''))===''){$out['invalid'][]=['aba'=>$label,'linha'=>$n,'motivo'=>'data, quantidade, custo ou documento inválidos'];return;}
            $addr=$map['addr']!==null?trim((string)($r[$map['addr']]??'')):'';
            if($addr!=='')$out['addresses'][$addr]=($out['addresses'][$addr]??0)+1;
            $desc=$map['desc']!==null?trim((string)($r[$map['desc']]??'')):'';
            if($desc!==''&&!isset($out['catalog'][$code]))$out['catalog'][$code]=$desc;
            $out['moves'][]=[$type,$code,$date,$doc,$qty,$cost,$map['tes']!==null?trim((string)($r[$map['tes']]??'')):'',$map['cc']!==null?mb_substr(trim((string)($r[$map['cc']]??'')),0,60):'',$addr,$n];
        });
    }
    if(!$out['stock'])throw new InvalidArgumentException('Nenhum produto encontrado na aba "'.$stockSheet.'".');
    return $out;
}

/** Projeto indicado pelos endereços da planilha (ou null se indefinido/misto). */
function cga_detect_project(array $parsed): ?string {
    $hits=[];foreach($parsed['addresses'] as $addr=>$n){$p=cga_project_from_address((string)$addr);if($p)$hits[$p]=($hits[$p]??0)+$n;}
    if(!$hits)return null;arsort($hits);return array_key_first($hits);
}

/**
 * Compara a planilha com o banco e, se $apply=true, grava tudo numa única transação.
 * Retorna o resumo (o mesmo usado na pré-visualização).
 */
function cga_import(PDO $pdo,array $parsed,string $slug,array $opts,bool $apply,?int $userId,array $file=[]): array {
    if(!isset(CGA_PROJECTS[$slug]))throw new InvalidArgumentException('Projeto inválido.');
    $projectKey=CGA_PROJECTS[$slug];
    $zeroMissing=!array_key_exists('zeroMissing',$opts)||!empty($opts['zeroMissing']);
    $st=$pdo->prepare('SELECT project_id,project_name FROM projects WHERE project_key=? AND is_active=1');$st->execute([$projectKey]);$proj=$st->fetch();
    if(!$proj)throw new InvalidArgumentException('Projeto não cadastrado no banco.');
    $projectId=(int)$proj['project_id'];
    $groupIds=[];foreach($pdo->query('SELECT group_id,group_code FROM item_groups')->fetchAll() as $g)$groupIds[$g['group_code']]=(int)$g['group_id'];
    $groupIndex=array_flip(CGA_GROUP_CODES);

    // ---------- movimentações da planilha que pertencem a este projeto
    $moves=[];$otherProject=0;$byProj=[];
    foreach($parsed['moves'] as $m){
        $p=$m[8]!==''?cga_project_from_address($m[8]):null;
        if($p!==null&&$p!==$slug){$otherProject++;continue;}
        $moves[]=$m;
    }
    $dates=array_column($moves,2);
    $refDate=$dates?max($dates):date('Y-m-d');
    $minDate=$dates?min($dates):null;

    // ---------- itens existentes do projeto
    $st=$pdo->prepare('SELECT i.item_id,i.source_key,i.item_code,i.description,i.quantity,i.total_value,i.last_movement_date,i.has_no_exit_history,i.is_modified,i.deleted_at,g.group_code FROM items i JOIN item_groups g ON g.group_id=i.group_id WHERE i.project_id=?');
    $st->execute([$projectId]);$existing=$st->fetchAll();
    $byCode=[];$noCode=[];
    foreach($existing as $e){ if($e['item_code']!==null&&$e['item_code']!=='')$byCode[$e['item_code']]=$e; else $noCode[(int)$e['item_id']]=$e; }

    // prefixos de 40 caracteres do catálogo da planilha (carga inicial truncava a descrição)
    $prefixCodes=[];foreach($parsed['catalog'] as $c=>$d){$prefixCodes[cga_desc_key(mb_substr($d,0,40))][$c]=true;}
    $fullIdx=[];$pfxIdx=[];
    foreach($noCode as $id=>$e){
        $fullIdx[cga_desc_key($e['description'])][]=$id;
        if(str_starts_with($e['source_key'],'b'))$pfxIdx[cga_desc_key(mb_substr($e['description'],0,40))][]=$id;
    }
    $linked=[];$usedNoCode=[];
    $link=function(string $code,string $desc)use(&$fullIdx,&$pfxIdx,&$usedNoCode,$noCode,$prefixCodes):?array{
        $free=fn(array $ids)=>array_values(array_filter($ids,fn($id)=>!isset($usedNoCode[$id])));
        $c=$free($fullIdx[cga_desc_key($desc)]??[]);
        if(count($c)===1){$usedNoCode[$c[0]]=true;return $noCode[$c[0]];}
        $p=cga_desc_key(mb_substr($desc,0,40));
        if(count($prefixCodes[$p]??[])===1){$c=$free($pfxIdx[$p]??[]);if(count($c)===1){$usedNoCode[$c[0]]=true;return $noCode[$c[0]];}}
        return null;
    };

    // ---------- plano dos itens (aba estoque)
    $plan=[];$warnings=$parsed['warnings'];$unknownGroup=[];
    foreach($parsed['stock'] as $code=>$s){
        $code=(string)$code; // chaves numéricas viram int no PHP
        $gc=substr((string)$code,0,2);
        if(!isset($groupIndex[$gc])&&$s['group']!=='')$gc=substr($s['group'],0,2);
        if(!isset($groupIndex[$gc])||!isset($groupIds[$gc])){$unknownGroup[]=$code;continue;}
        $cur=$byCode[$code]??null;$how=$cur?'code':null;
        if(!$cur){$cur=$link((string)$code,$s['desc']);if($cur){$how='desc';$linked[$code]=true;}}
        $plan[$code]=['code'=>(string)$code,'desc'=>mb_substr($s['desc'],0,255),'qty'=>round($s['qty'],3),'value'=>round($s['value'],4),'gc'=>$gc,'cur'=>$cur,'how'=>$how];
    }
    if($unknownGroup)$warnings[]=count($unknownGroup).' produto(s) com grupo não cadastrado foram ignorados (ex.: '.implode(', ',array_slice($unknownGroup,0,5)).').';

    // códigos que aceitam movimentação: itens da aba estoque + itens do projeto que já têm código
    $itemByCode=[];
    foreach($byCode as $c=>$e)$itemByCode[$c]=(int)$e['item_id'];
    foreach($plan as $c=>$p)if($p['cur'])$itemByCode[$c]=(int)$p['cur']['item_id'];
    $acceptCode=$itemByCode+array_fill_keys(array_keys($plan),0);

    // ---------- movimentações: chave de origem, duplicadas na própria planilha
    $prefix='erp:'.$projectKey.':';
    $fileMoves=[];$dupInFile=0;$ignoredService=0;$ignoredNoStock=0;$invalidQty=0;$negCost=0;$sigSeen=[];$occ=[];
    $lastFile=[];// code => ['E'=>date,'S'=>date]
    foreach($moves as $m){
        [$type,$code,$date,$doc,$qty,$cost,$tes,$cc]=$m;
        if(!isset($acceptCode[$code])){ if(preg_match('/^\d+$/',$code))$ignoredNoStock++; else $ignoredService++; continue; }
        if($qty<=0){$invalidQty++;continue;}
        $base=$prefix.$type.':'.$doc.':'.$code;
        $sig=$base.'|'.$date.'|'.round($qty,3).'|'.round($cost,2);
        if(isset($sigSeen[$sig])){$dupInFile++;continue;}
        $sigSeen[$sig]=true;
        $occ[$base]=($occ[$base]??0)+1;
        $ref=$occ[$base]>1?$base.'#'.$occ[$base]:$base;
        if($cost<0){$negCost++;$cost=0.0;}
        $unit=round($cost/$qty,4);
        $fileMoves[$ref]=['type'=>$type,'code'=>$code,'date'=>$date,'qty'=>round($qty,3),'unit'=>$unit,'doc'=>$doc,'tes'=>$tes,'cc'=>$cc];
        $k=$type==='S'?'S':'E';
        if(!isset($lastFile[$code][$k])||$date>$lastFile[$code][$k])$lastFile[$code][$k]=$date;
    }

    // movimentações já gravadas deste projeto
    $st=$pdo->prepare("SELECT m.movement_id,m.source_ref,m.item_id,m.quantity,m.unit_value,m.movement_date FROM stock_movements m WHERE m.source_ref LIKE ? ESCAPE '\\'");
    $st->execute([str_replace(['%','_'],['\%','\_'],$prefix).'%']);
    $dbMoves=[];foreach($st->fetchAll() as $r)$dbMoves[$r['source_ref']]=$r;
    $mvNew=[];$mvChanged=[];$mvSame=0;
    foreach($fileMoves as $ref=>$fm){
        $db=$dbMoves[$ref]??null;
        if(!$db){$mvNew[$ref]=$fm;continue;}
        $itemId=$itemByCode[$fm['code']]??0;
        $same=abs((float)$db['quantity']-$fm['qty'])<0.0005&&abs((float)$db['unit_value']-$fm['unit'])<0.00005&&$db['movement_date']===$fm['date']&&($itemId===0||(int)$db['item_id']===$itemId);
        if($same)$mvSame++; else $mvChanged[$ref]=$fm+['old'=>['qty'=>(float)$db['quantity'],'unit'=>(float)$db['unit_value'],'date'=>$db['movement_date']],'movement_id'=>(int)$db['movement_id']];
    }

    // datas de última saída/entrada já registradas no banco
    $st=$pdo->prepare("SELECT m.item_id,MAX(CASE WHEN m.movement_type='exit' THEN m.movement_date END) AS lx,MAX(CASE WHEN m.movement_type='entry' THEN m.movement_date END) AS le FROM stock_movements m JOIN items i ON i.item_id=m.item_id WHERE i.project_id=? GROUP BY m.item_id");
    $st->execute([$projectId]);$lastDb=[];foreach($st->fetchAll() as $r)$lastDb[(int)$r['item_id']]=$r;

    // ---------- comparação item a item
    $items=['new'=>[],'updated'=>[],'unchanged'=>0,'linked'=>count($linked),'manualOverwritten'=>0,'keptDeleted'=>0];$samples=[];
    $fmtDate=fn(?string $d)=>$d?substr($d,8,2).'/'.substr($d,5,2).'/'.substr($d,0,4):'—';
    foreach($plan as $code=>&$p){
        $code=$p['code'];$cur=$p['cur'];$iid=$cur?(int)$cur['item_id']:0;
        $lx=max($lastFile[$code]['S']??'',$iid?($lastDb[$iid]['lx']??''):'');
        $le=max($lastFile[$code]['E']??'',$iid?($lastDb[$iid]['le']??''):'');
        if($lx!==''){$p['dt']=$lx;$p['sem']=0;}
        elseif($le!==''){$p['dt']=$le;$p['sem']=1;}
        else{$p['dt']=$cur['last_movement_date']??null;$p['sem']=1;}
        if(!$cur){$items['new'][]=$code;if(count($samples)<60)$samples[]=['tipo'=>'novo','codigo'=>$code,'item'=>$p['desc'],'mudancas'=>['Saldo '.cga_fmt($p['qty']).' · R$ '.cga_fmt($p['value'],2)]];continue;}
        $ch=[];
        if(cga_desc_key($cur['description'])!==cga_desc_key($p['desc']))$ch[]='Descrição: '.$cur['description'].' → '.$p['desc'];
        if(abs((float)$cur['quantity']-$p['qty'])>=0.0005)$ch[]='Saldo: '.cga_fmt((float)$cur['quantity']).' → '.cga_fmt($p['qty']);
        if(abs((float)$cur['total_value']-$p['value'])>=0.00005){$dv=cga_fmt((float)$cur['total_value'],2)===cga_fmt($p['value'],2)?4:2;$ch[]='Valor: R$ '.cga_fmt((float)$cur['total_value'],$dv).' → R$ '.cga_fmt($p['value'],$dv);}
        if($cur['group_code']!==$p['gc'])$ch[]='Grupo: '.$cur['group_code'].' → '.$p['gc'];
        if(($cur['last_movement_date']??null)!==$p['dt']||(int)$cur['has_no_exit_history']!==$p['sem'])$ch[]=($p['sem']?'Última entrada (sem saída): ':'Última saída: ').$fmtDate($cur['last_movement_date']).' → '.$fmtDate($p['dt']);
        if($p['how']==='desc')$ch[]='Vinculado ao código '.$code;
        if((int)$cur['is_modified']===1){$ch[]='Edição manual substituída pelos dados da planilha';$items['manualOverwritten']++;}
        if($cur['deleted_at']!==null)$items['keptDeleted']++;
        if(!$ch){$items['unchanged']++;$p['skip']=true;continue;}
        $items['updated'][]=$code;
        if(count($samples)<60)$samples[]=['tipo'=>'atualizado','codigo'=>$code,'item'=>$p['desc'],'mudancas'=>$ch];
    }
    unset($p);

    // itens do ERP que saíram da aba estoque
    $matchedIds=[];foreach($plan as $p)if($p['cur'])$matchedIds[(int)$p['cur']['item_id']]=true;
    $missing=[];
    foreach($existing as $e){
        $id=(int)$e['item_id'];
        if(isset($matchedIds[$id])||$e['deleted_at']!==null)continue;
        $fromErp=($e['item_code']!==null&&$e['item_code']!=='')||str_starts_with($e['source_key'],'b');
        if(!$fromErp)continue; // item cadastrado manualmente no sistema: não é tocado
        if((float)$e['quantity']==0.0&&(float)$e['total_value']==0.0)continue;
        $missing[]=$e;
    }

    $lastBatch=$pdo->prepare('SELECT MAX(reference_date) FROM import_batches WHERE project_id=?');$lastBatch->execute([$projectId]);$lastRef=$lastBatch->fetchColumn()?:null;
    $sameFile=null;
    if(!empty($file['hash'])){$s2=$pdo->prepare('SELECT b.batch_id,b.created_at,b.file_name,u.full_name FROM import_batches b LEFT JOIN users u ON u.user_id=b.created_by WHERE b.file_sha256=? AND b.project_id=? ORDER BY b.batch_id DESC LIMIT 1');$s2->execute([$file['hash'],$projectId]);$sameFile=$s2->fetch()?:null;}
    $older=$lastRef!==null&&$refDate<$lastRef;

    $summary=[
        'project'=>$slug,'projectName'=>$proj['project_name'],'referenceDate'=>$refDate,'firstDate'=>$minDate,'lastImportedReference'=>$lastRef,
        'olderThanLast'=>$older,
        'sameFile'=>$sameFile?['batch'=>(int)$sameFile['batch_id'],'at'=>cga_local($sameFile['created_at']),'by'=>$sameFile['full_name'],'name'=>$sameFile['file_name']]:null,
        'rows'=>$parsed['rows'],
        'items'=>['new'=>count($items['new']),'updated'=>count($items['updated']),'unchanged'=>$items['unchanged'],'linked'=>$items['linked'],'manualOverwritten'=>$items['manualOverwritten'],'keptDeleted'=>$items['keptDeleted'],'missing'=>count($missing),'zeroMissing'=>$zeroMissing,'missingValue'=>round(array_sum(array_map(fn($e)=>(float)$e['total_value'],$missing)),2)],
        'movements'=>['new'=>count($mvNew),'updated'=>count($mvChanged),'unchanged'=>$mvSame,'duplicatedInFile'=>$dupInFile,'ignoredService'=>$ignoredService,'ignoredNoStock'=>$ignoredNoStock,'otherProject'=>$otherProject,'invalid'=>$invalidQty+count(array_filter($parsed['invalid'],fn($i)=>$i['aba']!=='estoque')),'negativeCost'=>$negCost],
        'invalidRows'=>array_slice($parsed['invalid'],0,20),'invalidCount'=>count($parsed['invalid']),
        'samples'=>$samples,
        'missingSamples'=>array_map(fn($e)=>['codigo'=>(string)$e['item_code'],'item'=>$e['description'],'saldo'=>(float)$e['quantity'],'valor'=>(float)$e['total_value']],array_slice($missing,0,20)),
        'warnings'=>$warnings,
    ];
    $summary['hasChanges']=$summary['items']['new']+$summary['items']['updated']+$summary['movements']['new']+$summary['movements']['updated']+($zeroMissing?count($missing):0)>0;
    if($negCost)$summary['warnings'][]=$negCost.' saída(s) com custo negativo na origem foram gravadas com custo zero.';
    if($otherProject)$summary['warnings'][]=$otherProject.' linha(s) de outro almoxarifado foram ignoradas.';
    if(!$apply)return $summary;

    // ================= GRAVAÇÃO =================
    if($older&&empty($opts['allowOlder']))throw new InvalidArgumentException('Esta planilha é mais antiga que a última importada para este projeto. Confirme a opção de importar planilha anterior para continuar.');
    $refObj=new DateTimeImmutable($refDate);
    $orig=function(array $p,int $mcount)use($slug,$groupIndex,$refObj){
        $dt=$p['dt'];$d=$dt?max(0,(int)floor(($refObj->getTimestamp()-(new DateTimeImmutable($dt))->getTimestamp())/86400)):999;
        return json_encode(['n'=>$p['desc'],'g'=>$groupIndex[$p['gc']],'q'=>$p['qty'],'v'=>$p['value'],'pr'=>$slug,'sem'=>(bool)$p['sem'],'dt'=>$dt,'d'=>$d,'u'=>(!$p['sem']&&$dt)?(new DateTimeImmutable($dt))->format('d/m/y'):'','movements'=>[],'mcount'=>$mcount,'src'=>'import'],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    };
    $pdo->beginTransaction();
    try{
        // trava de importação (liberada automaticamente no COMMIT/ROLLBACK; funciona com o pooler do Supabase)
        $got=false;for($t=0;$t<30&&!$got;$t++){$got=(bool)$pdo->query("SELECT pg_try_advisory_xact_lock(hashtext('cga_import'))")->fetchColumn();if(!$got)usleep(500000);}
        if(!$got)throw new RuntimeException('Outra importação está em andamento. Tente novamente em instantes.');
        $pdo->prepare('INSERT INTO import_batches(project_id,file_name,file_sha256,reference_date,created_by) VALUES(?,?,?,?,?)')->execute([$projectId,mb_substr((string)($file['name']??'planilha.xlsx'),0,255),(string)($file['hash']??str_repeat('0',64)),$refDate,$userId]);
        $batchId=(int)$pdo->lastInsertId();
        $ins=$pdo->prepare('INSERT INTO items(source_key,project_id,group_id,item_code,original_data,description,quantity,total_value,last_movement_date,has_no_exit_history,is_modified,created_by,updated_by) VALUES(?,?,?,?,?,?,?,?,?,?,0,?,?)');
        $upd=$pdo->prepare('UPDATE items SET group_id=?,item_code=?,original_data=?,description=?,quantity=?,total_value=?,last_movement_date=?,has_no_exit_history=?,is_modified=0,updated_by=? WHERE item_id=?');
        $keyExists=$pdo->prepare('SELECT 1 FROM items WHERE source_key=?');
        foreach($plan as $p){
            $code=$p['code'];
            if(!empty($p['skip']))continue;
            if(!$p['cur']){
                $key='n-'.$slug.'-'.preg_replace('/[^A-Za-z0-9_-]/','_',$code);
                $keyExists->execute([$key]);if($keyExists->fetchColumn())$key.='-'.$batchId;
                $ins->execute([$key,$projectId,$groupIds[$p['gc']],$code,$orig($p,0),$p['desc'],$p['qty'],$p['value'],$p['dt'],$p['sem'],$userId,$userId]);
                $itemByCode[$code]=(int)$pdo->lastInsertId();
            } else {
                $upd->execute([$groupIds[$p['gc']],$code,$orig($p,0),$p['desc'],$p['qty'],$p['value'],$p['dt'],$p['sem'],$userId,(int)$p['cur']['item_id']]);
            }
        }
        $zeroed=0;
        if($zeroMissing&&$missing){
            $z=$pdo->prepare('UPDATE items SET quantity=0,total_value=0,is_modified=0,original_data=?,updated_by=? WHERE item_id=?');
            foreach($missing as $e){
                $p=['desc'=>$e['description'],'gc'=>$e['group_code'],'qty'=>0,'value'=>0,'dt'=>$e['last_movement_date'],'sem'=>(int)$e['has_no_exit_history']];
                if(!isset($groupIndex[$p['gc']]))continue;
                $z->execute([$orig($p,0),$userId,(int)$e['item_id']]);$zeroed++;
            }
        }
        // movimentações novas (inserção em blocos)
        $note=fn(array $m)=>mb_substr('Importação CGA · lote '.$batchId.' · doc '.$m['doc'].($m['tes']!==''?' · TES '.$m['tes']:'').($m['cc']!==''?' · '.$m['cc']:''),0,500);
        $rows=[];
        foreach($mvNew as $ref=>$m){
            $iid=$itemByCode[$m['code']]??0;if(!$iid)continue;
            array_push($rows,$iid,$m['type']==='S'?'exit':'entry',$m['qty'],$m['unit'],$m['date'],$note($m),$ref,$batchId,$userId);
            if(count($rows)>=9*400){cga_insert_moves($pdo,$rows);$rows=[];}
        }
        if($rows)cga_insert_moves($pdo,$rows);
        $u=$pdo->prepare('UPDATE stock_movements SET item_id=?,quantity=?,unit_value=?,movement_date=?,notes=?,import_batch_id=? WHERE movement_id=?');
        foreach($mvChanged as $ref=>$m){$iid=$itemByCode[$m['code']]??0;if(!$iid)continue;$u->execute([$iid,$m['qty'],$m['unit'],$m['date'],$note($m),$batchId,$m['movement_id']]);}
        // contagem de movimentações no snapshot (permite "Restaurar original" enquanto não houver lançamentos manuais)
        $pdo->prepare("UPDATE items i SET original_data=jsonb_set(i.original_data,'{mcount}',to_jsonb(m.c)) FROM (SELECT item_id,COUNT(*) AS c FROM stock_movements GROUP BY item_id) m WHERE m.item_id=i.item_id AND i.project_id=? AND i.is_modified=0 AND i.original_data IS NOT NULL")->execute([$projectId]);
        $summary['batch']=$batchId;$summary['items']['zeroed']=$zeroed;
        $pdo->prepare('UPDATE import_batches SET summary=? WHERE batch_id=?')->execute([json_encode(['items'=>$summary['items'],'movements'=>$summary['movements'],'rows'=>$summary['rows']],JSON_UNESCAPED_UNICODE),$batchId]);
        audit($pdo,$userId,'import.committed','import_batch',(string)$batchId,['project'=>$projectKey,'file'=>$file['name']??null,'items'=>$summary['items'],'movements'=>$summary['movements']]);
        $pdo->commit();
    }catch(Throwable $e){ if($pdo->inTransaction())$pdo->rollBack(); throw $e; }
    return $summary;
}

function cga_insert_moves(PDO $pdo,array $flat): void {
    $n=intdiv(count($flat),9);
    $sql='INSERT INTO stock_movements(item_id,movement_type,quantity,unit_value,movement_date,notes,source_ref,import_batch_id,created_by) VALUES '.implode(',',array_fill(0,$n,'(?,?,?,?,?,?,?,?,?)'));
    $pdo->prepare($sql)->execute($flat);
}
function cga_fmt(float $v,int $dec=-1): string {
    if($dec<0)$dec=abs($v-round($v))<0.0005?0:3;
    return number_format($v,$dec,',','.');
}

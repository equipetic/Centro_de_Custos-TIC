<?php
require_once(__DIR__.'/report_rules.php');
// Cabeçalhos, tipos e valores são compartilhados pelas duas exportações.
// Texto sempre é tratado como texto no XLSX, inclusive chamados/IMEIs com zeros à esquerda.
function reportExportColumns(string $kind): array {
    return $kind==='entrada'?[
        ['Empresa','text'],['Produto','text'],['Código TIC','text'],['Fornecedor','text'],['Lote','int'],
        ['Data entrada','text'],['Quantidade original (conhecida)','int'],['Saldo atual do lote','int'],
        ['Valor unitário','money'],['Frete','money'],['Custo de compra','money'],['Valor transferido (referência)','money'],
        ['Movimentação','text'],['Número NF','text'],['Série NF','text'],['Chave NF-e','text'],['Anexo NF','text'],['Comprovante','text'],['Observação','text']
    ]:[
        ['Empresa','text'],['Produto','text'],['Código TIC','text'],['ID saída','int'],['Lote','int'],['Fornecedor do lote','text'],
        ['Data entrada','text'],['Data saída','text'],['Setor','text'],['Responsável','text'],['Número ticket','text'],['Tipo de custo','text'],
        ['Quantidade','int'],['Valor unitário registrado','money'],['Custo da saída','money'],['Valor transferido (referência)','money'],
        ['Movimentação','text'],['Cidade','text'],['Estado','text'],['IMEI / série','text'],['Comprovante','text'],['Observação','text']
    ];
}
function reportExportDate($value): string {
    if(!$value||substr((string)$value,0,10)==='0000-00-00') return '';
    $t=strtotime((string)$value);return $t===false?'':date('d/m/Y',$t);
}
function reportExportRow(string $kind,array $r): array {
    $code=$r['id_produto']?catalogCode((int)$r['id_produto']):'';
    $ref=(int)$r['transferencia']?$r['valor_ref']:null;
    if($kind==='entrada') return [
        $r['empresa'],$r['produto'],$code,$r['fornecedor'],$r['id_lote'],reportExportDate($r['data_mov']),
        $r['quantidade_original'],$r['saldo'],$r['valor_unitario'],$r['frete'],$r['custo'],$ref,reportMovement($r,$kind),
        $r['numero_nf'],$r['serie_nf'],$r['chave_nfe'],reportFileName($r['arquivo']),$r['id_documento'],$r['observacao']
    ];
    return [
        $r['empresa'],$r['produto'],$code,$r['id_registro'],$r['id_lote'],$r['fornecedor'],reportExportDate($r['data_lote']),reportExportDate($r['data_mov']),
        $r['setor'],$r['responsavel'],$r['ticket'],reportType($r['tipo_custo']),$r['quantidade_original'],$r['valor_unitario'],$r['custo'],$ref,
        reportMovement($r,$kind),$r['cidade'],$r['estado'],$r['series'],$r['id_documento'],$r['observacao']
    ];
}
function reportExportNumeric($v): ?string {
    if($v===null||$v==='') return null;
    $n=(string)$v;
    if(!preg_match('/^-?[0-9]+(?:\.[0-9]+)?$/D',$n)) throw new RuntimeException('Campo numérico inválido na exportação.');
    return $n;
}
function reportExportCsvCell($v,string $type): string {
    if($type==='text') return catalogCsv($v);
    $n=reportExportNumeric($v);
    if($n===null) return '';
    if($type==='money') return number_format((float)$n,2,',','.');
    return $n;
}
function reportExcelCol(int $n): string {
    $s='';while($n>0){$n--;$s=chr(65+$n%26).$s;$n=intdiv($n,26);}return $s;
}
function reportXmlText($v): string {
    $s=(string)$v;
    // XML 1.0 não aceita estes caracteres de controle.
    $s=preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u','',$s)??'';
    if(mb_strlen($s,'UTF-8')>32760) $s=mb_substr($s,0,32745,'UTF-8').' [truncado]';
    return htmlspecialchars($s,ENT_QUOTES|ENT_XML1|ENT_SUBSTITUTE,'UTF-8');
}
function reportExcelCell(string $ref,$v,string $type,bool $header=false): string {
    if($type!=='text'){
        $n=reportExportNumeric($v);
        if($n===null) return '<c r="'.$ref.'"/>';
        return '<c r="'.$ref.'"'.($type==='money'?' s="2"':'').'><v>'.$n.'</v></c>';
    }
    return '<c r="'.$ref.'" t="inlineStr"'.($header?' s="1"':'').'><is><t xml:space="preserve">'.reportXmlText($v).'</t></is></c>';
}
function reportWrite($stream,string $text): void {if(fwrite($stream,$text)!==strlen($text)) throw new RuntimeException('Falha ao gravar a exportação.');}
function reportExcelRow($stream,int $number,array $cols,array $values,bool $header=false): void {
    $xml='<row r="'.$number.'">';
    foreach($cols as $i=>$col) $xml.=reportExcelCell(reportExcelCol($i+1).$number,$values[$i]??null,$header?'text':$col[1],$header);
    reportWrite($stream,$xml.'</row>');
}
function reportExportRecords(mysqli $db,array $spec,string $order): Generator {
    $ordering=['recentes'=>'r.data_mov DESC,r.id_registro DESC','antigos'=>'r.data_mov ASC,r.id_registro ASC','valor'=>'r.custo DESC,r.id_registro DESC','nome'=>'r.produto ASC,r.id_registro DESC'][$order]??'r.data_mov DESC,r.id_registro DESC';
    $stmt=$db->prepare('SELECT r.*'.$spec['from'].' ORDER BY '.$ordering);
    try{
        $params=$spec['params'];
        if($spec['types']!=='') $stmt->bind_param($spec['types'],...$params);
        $stmt->execute();$result=$stmt->get_result();
        try{while($r=$result->fetch_assoc())yield $r;}finally{$result->free();}
    }finally{$stmt->close();}
}
// Arquivo OpenXML real (.xlsx), sem dependência de Composer; exige extensão php_zip.
function reportBuildXlsx(string $kind,array $cols,iterable $records): string {
    if(!class_exists('ZipArchive')) throw new DomainException('A extensão ZIP do PHP não está habilitada. Use o CSV.');
    $sheet=tempnam(sys_get_temp_dir(),'tic_sheet_');$file=tempnam(sys_get_temp_dir(),'tic_xlsx_');
    if($sheet===false||$file===false){if($sheet!==false)@unlink($sheet);if($file!==false)@unlink($file);throw new RuntimeException('Não foi possível preparar o arquivo.');}
    $stream=null;$zip=null;$opened=false;$ok=false;
    try{
        $stream=fopen($sheet,'wb');if(!$stream)throw new RuntimeException('Não foi possível criar a planilha.');
        reportWrite($stream,'<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews><cols><col min="1" max="'.count($cols).'" width="22" customWidth="1"/></cols><sheetData>');
        reportExcelRow($stream,1,$cols,array_column($cols,0),true);$n=1;
        foreach($records as $r){if(++$n>1048576)throw new DomainException('A seleção excede o limite de linhas do Excel. Divida o período ou use CSV.');reportExcelRow($stream,$n,$cols,reportExportRow($kind,$r));}
        reportWrite($stream,'</sheetData><autoFilter ref="A1:'.reportExcelCol(count($cols)).$n.'"/></worksheet>');
        fclose($stream);$stream=null;
        $zip=new ZipArchive();
        if($zip->open($file,ZipArchive::CREATE|ZipArchive::OVERWRITE)!==true) throw new RuntimeException('Não foi possível compactar o Excel.');
        $opened=true;
        $parts=[
        '[Content_Types].xml'=>'<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>',
        '_rels/.rels'=>'<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>',
        'xl/workbook.xml'=>'<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="'.($kind==='entrada'?'Entradas':'Saídas').'" sheetId="1" r:id="rId1"/></sheets></workbook>',
        'xl/_rels/workbook.xml.rels'=>'<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>',
        'xl/styles.xml'=>'<?xml version="1.0" encoding="UTF-8"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><color rgb="FFFFFFFF"/><sz val="11"/><name val="Calibri"/></font></fonts><fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF19191B"/><bgColor indexed="64"/></patternFill></fill></fills><borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="3"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/><xf numFmtId="4" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/></cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>'
        ];
        foreach($parts as $name=>$xml)if(!$zip->addFromString($name,$xml))throw new RuntimeException('Falha ao montar a planilha.');
        if(!$zip->addFile($sheet,'xl/worksheets/sheet1.xml'))throw new RuntimeException('Falha ao adicionar os dados.');
        if(!$zip->close())throw new RuntimeException('Falha ao finalizar o Excel.');
        $opened=false;$ok=true;return $file;
    }finally{
        if(is_resource($stream))fclose($stream);
        if($opened)@$zip->close();
        @unlink($sheet);if(!$ok)@unlink($file);
    }
}

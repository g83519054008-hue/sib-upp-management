<?php
declare(strict_types=1);
use Sib\Management\{McpMetadata,McpQuery,McpReader,McpContract,McpToolAdapter,McpGateway,OData,Excel,MetadataTransport,TimedTransport,Diagnostics,Queue};
foreach (['Config','Transport','PublishedSchema','Report','Tools','ReportRequest','DocumentCatalog','DocumentReport','ManagementSummary','ManagedReport','AccountingLedger','StockDiscrepancy','OData','Journal','Queue','Excel','McpMetadata','McpQuery','McpReader','McpContract','McpReadTools','McpUppVerified','McpToolAdapter','McpGateway','Diagnostics'] as $name)
    require_once __DIR__.'/../module/ooosib.management/lib/'.$name.'.php';
function checkMcp(bool $ok,string $label):void { if (!$ok) throw new RuntimeException($label);echo "PASS: $label\n"; }
final class NativeFixture implements MetadataTransport,TimedTransport {
    public array $calls=[];public int $metadataCalls=0;
    public function __construct(private string $xml,private array $replies=[]) {}
    public function metadata(string $url,array $basic):string { $this->metadataCalls++;checkMcp(str_ends_with($url,'/$metadata'),'Metadata endpoint fixed');return $this->xml; }
    public function json(string $method,string $url,array $headers,?array $body=null,?array $basic=null):array {
        $this->calls[]=[$method,$url,$body,$basic];if (!$this->replies) throw new RuntimeException('Unexpected fixture request: '.($method==='GET'?'GET':'AI'));
        $reply=array_shift($this->replies);return $reply instanceof Closure?$reply($body):$reply;
    }
    public function jsonWithin(int $ms,string $method,string $url,array $headers,?array $body=null,?array $basic=null):array {return $this->json($method,$url,$headers,$body,$basic);}
}
$xml=<<<'XML'
<edmx:Edmx xmlns:edmx="http://schemas.microsoft.com/ado/2007/06/edmx"><edmx:DataServices>
<Schema xmlns="http://schemas.microsoft.com/ado/2009/11/edm" Namespace="StandardODATA">
<EntityType Name="Catalog_Test"><Key><PropertyRef Name="Ref_Key"/></Key><Property Name="Ref_Key" Type="Edm.Guid"/>
<Property Name="Description" Type="Edm.String"/><Property Name="DeletionMark" Type="Edm.Boolean"/><Property Name="Password" Type="Edm.String"/>
<Property Name="Quantity" Type="Edm.Int64"/></EntityType>
<EntityType Name="Catalog_Организации"><Key><PropertyRef Name="Ref_Key"/></Key><Property Name="Ref_Key" Type="Edm.Guid"/><Property Name="Description" Type="Edm.String"/></EntityType>
<EntityType Name="AccumulationRegister_Test"><Property Name="RecordSet" Type="Collection(StandardODATA.Row)"/></EntityType>
<EntityType Name="AccumulationRegister_Test_RecordType"><Property Name="Period" Type="Edm.DateTime"/><Property Name="Организация_Key" Type="Edm.Guid"/><Property Name="Amount" Type="Edm.Double"/>
<Property Name="Project" Type="Edm.String"/><Property Name="Project_Type" Type="Edm.String"/><Property Name="SecretToken" Type="Edm.String"/></EntityType>
<EntityType Name="InformationRegister_Test"><Property Name="Period" Type="Edm.DateTime"/><Property Name="Amount" Type="Edm.Decimal"/></EntityType>
<EntityType Name="Document_Test"><Key><PropertyRef Name="Ref_Key"/></Key><Property Name="Ref_Key" Type="Edm.Guid"/><Property Name="Number" Type="Edm.String"/><Property Name="Date" Type="Edm.DateTime"/>
<Property Name="Posted" Type="Edm.Boolean"/><Property Name="СуммаДокумента" Type="Edm.Double"/><Property Name="НомерВходящегоДокумента" Type="Edm.String"/>
<Property Name="Items" Type="Collection(StandardODATA.Document_Test_Items_RowType)"/><Property Name="Binary" Type="Edm.Binary"/></EntityType>
<ComplexType Name="Document_Test_Items_RowType"><Property Name="LineNumber" Type="Edm.Int64"/><Property Name="Quantity" Type="Edm.Double"/></ComplexType>
<ComplexType Name="AccumulationRegister_Test_Turnover"><Property Name="Организация_Key" Type="Edm.Guid"/><Property Name="AmountTurnover" Type="Edm.Double"/></ComplexType>
<EntityContainer Name="Container">
<EntitySet Name="Catalog_Test" EntityType="StandardODATA.Catalog_Test"/><EntitySet Name="Catalog_Организации" EntityType="StandardODATA.Catalog_Организации"/>
<EntitySet Name="AccumulationRegister_Test" EntityType="StandardODATA.AccumulationRegister_Test"/>
<EntitySet Name="AccumulationRegister_Test_RecordType" EntityType="StandardODATA.AccumulationRegister_Test_RecordType"/>
<EntitySet Name="InformationRegister_Test" EntityType="StandardODATA.InformationRegister_Test"/>
<EntitySet Name="Document_Test" EntityType="StandardODATA.Document_Test"/>
<FunctionImport Name="Turnovers" IsBindable="true" IsSideEffecting="false" ReturnType="Collection(StandardODATA.AccumulationRegister_Test_Turnover)">
<Parameter Name="bindingParameter" Type="StandardODATA.AccumulationRegister_Test"/><Parameter Name="Condition" Type="Edm.String"/><Parameter Name="Dimensions" Type="Edm.String"/>
<Parameter Name="StartPeriod" Type="Edm.DateTime"/><Parameter Name="EndPeriod" Type="Edm.DateTime"/></FunctionImport>
<FunctionImport Name="Delete" IsBindable="true" IsSideEffecting="true" ReturnType="Collection(StandardODATA.AccumulationRegister_Test_Turnover)"/>
</EntityContainer></Schema></edmx:DataServices></edmx:Edmx>
XML;
$cfg=['base_url'=>'https://odata.example.invalid/standard.odata','username'=>'fixture','password'=>'fixture-password','max_rows'=>3];
$aiCfg=['base_url'=>'https://ai.example.invalid','api_key'=>'fake','model'=>'test','allow_data_to_ai'=>true,'max_rounds'=>7];
$org='42123456-9abc-4def-8123-456789ababab';$product='43123456-9abc-4def-8123-456789ababab';$other='44123456-9abc-4def-8123-456789ababab';$today=new DateTimeImmutable('2026-12-27');$guard=fn()=>null;
$meta=McpMetadata::parse($xml);
checkMcp(count($meta['entities'])===6&&$meta['entities']['Catalog_Test']['keys']===['Ref_Key']&&count($meta['functions'])===1,'Upstream metadata class, keys and read-only signature');
checkMcp(McpQuery::contains('Description',"a_%[\\'") === "substringof('a[_][%][[]\\\\''', Description)",'Port of upstream substringof escaping, wildcards, apostrophe and backslash');
checkMcp(str_contains(McpQuery::query(['filter'=>"Description eq 'a b'"]), '%20')&&!str_contains(McpQuery::query(['filter'=>"a b"]),'+'),'Query encodes spaces as %20');
$reg=$meta['entities']['AccumulationRegister_Test_RecordType'];
checkMcp(McpQuery::condition($reg,['field'=>'Period','op'=>'eq','value'=>'2026-11-07'],[])==="(Period ge datetime'2026-11-07T00:00:00' and Period le datetime'2026-11-07T23:59:59')",'Date equality includes entire day');
checkMcp(str_contains(McpQuery::condition($reg,['field'=>'Project','op'=>'eq','value'=>$product,'type'=>'Catalog_Test'],$meta['entities']),"cast(guid'".$product."', 'Catalog_Test')"),'Composite reference cast uses published type');
$od=new NativeFixture($xml,[['value'=>[['Description'=>'Б','Ref_Key'=>$other,'Quantity'=>'12'],['Description'=>'А','Ref_Key'=>$product,'Quantity'=>'9']]],['value'=>[['Amount'=>'3.25'],['Amount'=>'4.25']]]]);
$reader=new McpReader($od,$cfg);
$r=$reader->readCatalog(['catalog'=>'Catalog_Test','select'=>['Ref_Key','Description','Quantity'],'orderBy'=>'Quantity']);
checkMcp($r['rows'][0]['Quantity']==='9'&&str_contains(rawurldecode($od->calls[0][1]),'$orderby=Quantity asc,Ref_Key asc')&&str_contains(rawurldecode($od->calls[0][1]),'DeletionMark eq false'),'Catalog stable Ref_Key tie and numeric order, deleted hidden');
$r=$reader->readRegister(['register'=>'AccumulationRegister_Test','select'=>['Amount'],'from'=>'2026-11-01','to'=>'2026-11-07']);
checkMcp($r['entity']['entitySet']==='AccumulationRegister_Test_RecordType'&&count($od->calls)===2&&str_contains(rawurldecode($od->calls[1][1]),"Period le datetime'2026-11-07T23:59:59'")&&str_contains($od->calls[1][1],'$skip=0'),'Register uses flat RecordType and one GET');
try {$reader->readRegister(['register'=>'InformationRegister_Test','select'=>['Amount'],'organization'=>$org]);throw new RuntimeException('Missing org filter silently ignored');}catch(InvalidArgumentException){}
try {$reader->readCatalog(['catalog'=>'Catalog_Test','select'=>['Password']]);throw new RuntimeException('Secret field accepted');}catch(InvalidArgumentException){}
checkMcp(count($od->calls)===2&&$od->metadataCalls===1,'Inapplicable filters and secret fields rejected before GET');
$cache=sys_get_temp_dir().'/mcp-meta-'.bin2hex(random_bytes(5));mkdir($cache,0700);
try {$a=new NativeFixture($xml);$b=new NativeFixture($xml);(new McpReader($a,$cfg,$cache))->metadata();(new McpReader($b,$cfg,$cache))->metadata();checkMcp($a->metadataCalls===1&&$b->metadataCalls===0,'Metadata TTL cache survives separate requests');}finally{foreach(glob($cache.'/*')?:[] as $f)unlink($f);rmdir($cache);}
$vOD=new NativeFixture($xml,[['value'=>[['Организация_Key'=>$org,'AmountTurnover'=>'10.25']]]]);
$v=new McpReader($vOD,$cfg);$defs=$v->virtualDefinitions('AccumulationRegister_Test');
checkMcp(isset($defs['Turnovers'])&&!isset($defs['Delete']),'UPP publishes only typed GET virtual functions');
$vr=$v->readVirtual(['register'=>'AccumulationRegister_Test','function'=>'Turnovers','select'=>['Организация_Key','AmountTurnover'],'dimensions'=>['Организация'],'from'=>'2026-11-01','to'=>'2026-11-07']);
checkMcp($vr['rows'][0]['AmountTurnover']==='10.25'&&str_contains(rawurldecode($vOD->calls[0][1]),"Dimensions='Организация'")&&str_contains(rawurldecode($vOD->calls[0][1]),"EndPeriod=datetime'2026-11-07T23:59:59'"),'UPP virtual read: exact dates and dimensions');
$capOD=new NativeFixture($xml,[['value'=>[['Amount'=>'1'],['Amount'=>'2'],['Amount'=>'3'],['Amount'=>'4']]],['value'=>[['Amount'=>'1'],['Amount'=>'2'],['Amount'=>'3'],['Amount'=>'4']]]]);
$tools=new McpToolAdapter(new McpReader($capOD,$cfg),new OData($capOD,$cfg));
$a=['register'=>'InformationRegister_Test','select'=>['Amount'],'pageSize'=>1,'organization'=>null];$r=$tools->execute('read_schema_read_register',$a,$today,$guard);
checkMcp($r['truncated']===true&&!isset($r['nextOffset'])&&$r['completeSelection']===false&&$r['matched']===3,'Upstream capped register has no unsafe continuation');
$r=$tools->execute('read_schema_read_register',$a+['offset'=>1],$today,$guard);
checkMcp($r['status']==='invalid_arguments','Capped offset rejected, not a second server page');
$catalogRows=[['Ref_Key'=>$org,'Description'=>'Тест ООО'],['Ref_Key'=>$product,'Description'=>'Тест 2']];
$liveOD=new NativeFixture($xml,[['value'=>$catalogRows],['value'=>$catalogRows],['value'=>[['Ref_Key'=>$product,'Number'=>'0000-000033','Date'=>'2026-11-02T00:00:00','Posted'=>true,'СуммаДокумента'=>'15.20','НомерВходящегоДокумента'=>'']]],['Ref_Key'=>$product,'Number'=>'0000-000033','Date'=>'2026-11-02T00:00:00','Posted'=>true,'СуммаДокумента'=>'15.20','Items'=>[['LineNumber'=>'2','Quantity'=>'3.5'],['LineNumber'=>'1','Quantity'=>'2.5']],'Binary'=>'omit']]);
$tools=new McpToolAdapter(new McpReader($liveOD,$cfg),new OData($liveOD,$cfg));
$cat=['catalog'=>'Catalog_Test','select'=>['Ref_Key','Description'],'pageSize'=>1];
$r=$tools->execute('read_schema_read_catalog',$cat,$today,$guard);
checkMcp(isset($r['nextOffset'])&&$r['nextOffset']===1&&str_starts_with($r['rows'][0]['Ref_Key'],'ref_')&&!str_contains(json_encode($r),$org),'Page result uses opaque references and offset');
$r2=$tools->execute('read_schema_read_catalog',$cat+['offset'=>1,'snapshot'=>$r['snapshot']],$today,$guard);
checkMcp(!isset($r2['dataChanged'])&&$r2['snapshot']===$r['snapshot']&&count($r2['rows'])===1,'Stable upstream snapshot across pages');
$doc=$tools->execute('read_document_search_documents',['entitySet'=>'Document_Test','number'=>'33','postedOnly'=>true],$today,$guard);
checkMcp($doc['status']==='ok'&&$doc['rows'][0]['Number']==='0000-000033'&&str_contains(rawurldecode($liveOD->calls[2][1]),"endswith(Number, '33')"),'Upstream number matching and explicit document type');
$tab=$tools->execute('read_document_get_document',['entitySet'=>'Document_Test','ref'=>$doc['rows'][0]['Ref_Key'],'table'=>'Items'],$today,$guard);
checkMcp($tab['status']==='ok'&&$tab['rows'][0]['LineNumber']==='1'&&isset($tab['table_id']),'Document table sorted by LineNumber, local table retained');
$xls=$tools->execute('export_excel',['table_ids'=>[$tab['table_id']]],$today,$guard);
$path=sys_get_temp_dir().'/mcp-'.bin2hex(random_bytes(5)).'.xlsx';
file_put_contents($path,Excel::create($tools->attachment(),sys_get_temp_dir()));
try {$book=\PhpOffice\PhpSpreadsheet\IOFactory::load($path);checkMcp($xls['excel_ready']&&$book->getActiveSheet()->getHighestRow()>5,'Native port Excel opens');$book->disconnectWorksheets();}finally{unlink($path);}
function mcpCall(string $name,array $args,string $id):array {return ['choices'=>[['message'=>['tool_calls'=>[['type'=>'function','id'=>$id,'function'=>['name'=>$name,'arguments'=>json_encode($args,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]]]]]]];}
$od=new NativeFixture($xml,[['value'=>[['Ref_Key'=>$org,'Description'=>'Тест ООО']]]]);
$ai=new NativeFixture($xml,[mcpCall('read_schema_read_catalog',['catalog'=>'Catalog_Test','select'=>['Ref_Key','Description']],'c1'),mcpCall('export_excel',['table_ids'=>['table_1']],'c2'),['choices'=>[['message'=>['content'=>'Готово.']]]]]);
$gateway=new McpGateway($ai,$aiCfg,new McpToolAdapter(new McpReader($od,$cfg),new OData($od,$cfg)));
$result=$gateway->answer('Покажи неизвестный справочник и Excel',$guard,null,$today);
$names=array_column(array_column($ai->calls[0][2]['tools'],'function'),'name');
checkMcp(in_array('read_schema_read_catalog',$names,true)&&!in_array('read_data',$names,true)&&!in_array('run_report',$names,true)&&$result['plan_route']==='mcp_native'&&$result['attachment']!==null&&count($od->calls)===1&&!str_contains(json_encode($ai->calls),$org),'Actual Function Calling loop uses native upstream-style contract exclusively');
checkMcp(str_contains(file_get_contents(__DIR__.'/../module/ooosib.management/bin/worker.php'),'new \\Sib\\Management\\McpGateway('),'Production worker invokes the native gateway');

// Read limit is a selection limit, independent of bounded AI pages and XLSX.
$rows=[];for($i=1;$i<=22;$i++) $rows[]=['Description'=>sprintf('Ед. %02d',$i)];
$cfgWide=array_replace($cfg,['max_rows'=>100]);
$od=new NativeFixture($xml,[['value'=>$rows],['value'=>$rows]]);
$adapter=new McpToolAdapter(new McpReader($od,$cfgWide));
$r=$adapter->execute('read_schema_read_catalog',['catalog'=>'Catalog_Test','select'=>['Description'],'limit'=>3,'pageSize'=>1],$today,$guard);
checkMcp($r['matched']===22&&$r['selected']===3&&$r['returned']===1&&$r['nextOffset']===1,'Selection limit distinct from page size');
$x=$adapter->execute('export_excel',['table_ids'=>[$r['table_id']]],$today,$guard);
checkMcp($x['exportedRows']===[3]&&count($adapter->attachment()['tables'][0]['rows'])===3,'No repeated export limit required');
$path=sys_get_temp_dir().'/mcp-'.bin2hex(random_bytes(5)).'.xlsx';
file_put_contents($path,Excel::create($adapter->attachment(),sys_get_temp_dir()));
try {$book=\PhpOffice\PhpSpreadsheet\IOFactory::load($path);$sheet=$book->getActiveSheet();$values=array_column($sheet->toArray(),'0');checkMcp(count(array_filter($values,static fn($v)=>is_string($v)&&preg_match('/^Ед\. \d+$/u',$v)))===3,'Workbook contains exactly three data rows');$book->disconnectWorksheets();}finally{unlink($path);}
$r=$adapter->execute('read_schema_read_catalog',['catalog'=>'Catalog_Test','select'=>['Description'],'pageSize'=>1],$today,$guard);
$x=$adapter->execute('export_excel',['table_ids'=>[$r['table_id']]],$today,$guard);
checkMcp($r['selected']===22&&$r['returned']===1&&$x['exportedRows']===[22],'Preview never shrinks an unrestricted export');

// The reference's type is learned from published source, including after a dialogue turn.
$od=new NativeFixture($xml,[['value'=>[['Ref_Key'=>$product,'Description'=>'Тестовый объект']]]]);
$adapter=new McpToolAdapter(new McpReader($od,$cfg));
$r=$adapter->execute('read_schema_read_catalog',['catalog'=>'Catalog_Test','select'=>['Ref_Key','Description']],$today,$guard);
$token=$r['rows'][0]['Ref_Key'];
$saved=$adapter->retainedReferences($token);
checkMcp(($saved[$token]['type']??null)==='Catalog_Test','Opaque reference stores actual published source');
$od=new NativeFixture($xml,[['value'=>[['Ref_Key'=>$org,'Description'=>'Тест ООО']]],['value'=>[['Amount'=>'42.00']]]]);
$adapter=new McpToolAdapter(new McpReader($od,$cfg));
$adapter->restoreReferences($saved);
$regArgs=['register'=>'AccumulationRegister_Test','select'=>['Amount'],'organization'=>'Тест ООО','from'=>'2026-11-01','to'=>'2026-11-07','filters'=>[['field'=>'Project','op'=>'eq','value'=>$token]],'limit'=>3];
$r=$adapter->execute('read_schema_read_register',$regArgs,$today,$guard);
$actual=rawurldecode($od->calls[1][1]);
checkMcp($r['status']==='ok'&&str_contains($actual,"Организация_Key eq guid'$org'")&&str_contains($actual,"Project eq cast(guid'$product', 'Catalog_Test')")&&($r['appliedScope']['filters'][0]['type']??null)==='Catalog_Test'&&!str_contains(json_encode($r),$product),'Typed composite reference and exact organization reach GET; scope echoed without GUID');
$regArgs['filters'][0]['op']='contains';
$r=$adapter->execute('read_schema_read_register',$regArgs,$today,$guard);
checkMcp($r['status']==='invalid_arguments'&&str_contains($r['message'],'eq/ne')&&count($od->calls)===2,'Invalid composite contains returns actionable error, no widened GET');
$schema=$adapter->definitions()['read_schema_read_register']['function']['parameters'];
$noOrg=$regArgs;unset($noOrg['organization']);
checkMcp(McpContract::problem($noOrg,$schema)['field']==='arguments.organization','Missing organization decision rejected by function contract');
$noOrg['organization']=null;
checkMcp(McpContract::problem($noOrg,$schema)===null,'Explicit null supports unfiltered register, no mandatory organization restriction');

// Former opaque string-only context still restores; unknown type requires explicit entity set.
$adapter->restoreReferences(['ref_000000000001'=>$other]);
$regArgs['filters']=[['field'=>'Project','op'=>'eq','value'=>'ref_000000000001']];
$r=$adapter->execute('read_schema_read_register',$regArgs,$today,$guard);
checkMcp($r['status']==='invalid_arguments'&&str_contains($r['message'],'type')&&count($od->calls)===2,'Unknown reference type is explicitly requested, never invented');

// Large model-requested pages do not forward a whole local data selection.
$rows=[];for($i=1;$i<=115;$i++) $rows[]=['Amount'=>(string)$i];
$od=new NativeFixture($xml,[['value'=>$rows]]);
$adapter=new McpToolAdapter(new McpReader($od,array_replace($cfg,['max_rows'=>200])));
$r=$adapter->execute('read_schema_read_register',['register'=>'InformationRegister_Test','select'=>['Amount'],'organization'=>null,'pageSize'=>500],$today,$guard);
checkMcp($r['status']==='ok'&&$r['selected']===115&&$r['returned']<=50&&isset($r['nextOffset'])&&strlen(json_encode($r,JSON_UNESCAPED_UNICODE))<4000,'Bounded model page, explicit unfiltered scope, full local selection');
$x=$adapter->execute('export_excel',['table_ids'=>[$r['table_id']]],$today,$guard);
checkMcp($x['exportedRows']===[115],'Full local Excel independent of bounded model page');

// Check observes the new metadata route even without the old sources profile.
$dir=sys_get_temp_dir().'/mcp-diag-'.bin2hex(random_bytes(5));
mkdir($dir,0700);
try {
    $q=new Queue($dir);
    $diagOD=new NativeFixture($xml,[['value'=>[['Ref_Key'=>$org]]]]);
    $diagAI=new NativeFixture($xml,[]);
    $diagnostic=Diagnostics::probes(['odata'=>$cfg],$q,$diagAI,$diagOD,'0.3.5',time());
    $odataHealth=$diagnostic['odata']();
    $sourcesHealth=$diagnostic['sources']();
    checkMcp(is_string($odataHealth)&&str_contains($odataHealth,'контрольный GET выполнены')&&$diagOD->metadataCalls===1
        &&count($diagOD->calls)===1&&$diagOD->calls[0][0]==='GET'&&str_contains(rawurldecode($diagOD->calls[0][1]),'Catalog_Организации')
        &&str_contains(rawurldecode($diagOD->calls[0][1]),'$top=1')&&str_contains(rawurldecode($diagOD->calls[0][1]),'$select=Ref_Key'),
        'Diagnostics uses fresh metadata and one minimal GET without a profile');
    checkMcp(str_contains($sourcesHealth['text'],'6 объектов опубликовано')&&str_contains($sourcesHealth['text'],'26 инструментов чтения зарегистрировано')
        &&str_contains($sourcesHealth['text'],'не каждый объект и не расчёты')&&str_contains($sourcesHealth['text'],'профиль сверенных методик УПП не подключён')
        &&!str_contains($sourcesHealth['text'],$org)&&$sourcesHealth['code']==='ok','Diagnostics distinguishes published entities and registered read tools from verified calculations');
    $badOD=new NativeFixture($xml,[['unexpected'=>true]]);
    $diagnostic=Diagnostics::probes(['odata'=>$cfg],$q,$diagAI,$badOD,'0.3.5',time());
    try {$diagnostic['odata']();throw new RuntimeException('Unexpected response accepted');}
    catch (\Sib\Management\UpstreamError $e){ checkMcp($e->reason==='response','Diagnostic GET requires valid OData response'); }
} finally {rmdir($dir);}
foreach (['статус'=>'status','СТАТУС!'=>'status','/статус'=>'status','status'=>'status','сброс'=>'reset','СБРОС.'=>'reset',
    '/сброс'=>'reset','reset'=>'reset','проверка'=>'check','check'=>'check','/check'=>'check'] as $command=>$expected) {
    checkMcp(Diagnostics::command($command)===$expected,'Recognized command '.$command);
}
checkMcp(Diagnostics::command('Покажи статус платежа')===null&&Diagnostics::command('сброс за год')===null,'Ordinary questions are not service commands');

// Policies are delivered to the model, not interpreted by PHP.
$policyOD=new NativeFixture($xml,[]);
$policyAI=new NativeFixture($xml,[[ 'choices'=>[['message'=>['content'=>'Ответ.']]] ]]);
(new McpGateway($policyAI,$aiCfg,new McpToolAdapter(new McpReader($policyOD,$cfg))))->answer('Покажи платежи',$guard,null,$today);
$policy=$policyAI->calls[0][2]['messages'][0]['content'];
checkMcp(str_contains($policy,'ВСЕГДА заменяют прежние')&&str_contains($policy,'разбивкой по календарным годам')
    &&str_contains($policy,'все доступные организации')&&str_contains($policy,'исходящие платежи')&&$policyOD->calls===[],
    'Default scope and financial-policy prompt delivered without PHP interpreting the question');

<?php
declare(strict_types=1);
// Синтетические ответы транспорта. Проверяется только действующий контракт MCP, без прежнего планировщика.
use Sib\Management\{McpUppVerified,OData,Transport,Excel};
foreach (['Config','Transport','Report','Tools','ReportRequest','DocumentCatalog','DocumentReport','ManagementSummary','ManagedReport','AccountingLedger','StockDiscrepancy','OData','Queue','Excel','McpQuery','McpUppVerified'] as $name) {
    require_once __DIR__.'/../module/ooosib.management/lib/'.$name.'.php';
}
function verifyTemplate(bool $ok,string $label): void {
    if (!$ok) throw new RuntimeException($label);
    echo "PASS: $label\n";
}
final class TemplateFixture implements Transport {
    public array $calls=[];
    public function __construct(private array $replies) {}
    public function json(string $method,string $url,array $headers,?array $body=null,?array $basic=null):array {
        if ($method!=='GET'||$body!==null) throw new RuntimeException('Unexpected write');
        $this->calls[]=[$method,$url];
        if (!$this->replies) throw new RuntimeException('Unexpected GET');
        return array_shift($this->replies);
    }
}
$profile=json_decode(file_get_contents(__DIR__.'/../config/upp13.sources.json'),true,64,JSON_THROW_ON_ERROR);
$cfg=['base_url'=>'https://odata.example.invalid/standard.odata','username'=>'read','password'=>'fake','max_rows'=>1000]+$profile;
$org='11111111-1111-4111-8111-111111111111';
$project='22222222-2222-4222-8222-222222222222';
$orgRow=['Ref_Key'=>$org,'Description'=>'Тест ООО'];
$projectRow=['Ref_Key'=>$project,'Description'=>'Демо проект'];
$common=['organization'=>'Тест ООО','from'=>'2026-11-01','to'=>'2026-11-30','excel'=>true];
$rankOrg=$org;$rankName=['value'=>[$orgRow]];
$summaryFixtures=[$rankName,
    ['value'=>[['Организация_Key'=>$rankOrg,'СтоимостьTurnover'=>'8.45']]],
    ['value'=>[['Организация_Key'=>$rankOrg,'СтоимостьTurnover'=>'17.55','НДСTurnover'=>'2.92']]],
    ['value'=>[['Организация_Key'=>$rankOrg,'СуммаУпрBalance'=>'22.20']]],
    ['value'=>[['Организация_Key'=>$rankOrg,'ПриходРасход'=>'Приход','СуммаУпрTurnover'=>'27.10'],
        ['Организация_Key'=>$rankOrg,'ПриходРасход'=>'Расход','СуммаУпрTurnover'=>'-13.11']]],
    ['value'=>[['Организация_Key'=>$rankOrg,'СуммаУпрClosingBalance'=>'-0.77']]],
];

$summaryOD=new TemplateFixture($summaryFixtures);
$summary=(new McpUppVerified(new OData($summaryOD,$cfg)))->execute('upp_management_summary',$common,fn()=>null);
$table=$summary['attachment']['tables'][0]??[];
verifyTemplate($summary['status']==='ok' && count($summaryOD->calls)===6
    && array_column($table['rows'],'ЗначениеПоказателя')===['8.45','17.55','2.92','22.20','27.10','13.11','13.990000','-0.77'],
    'Директорская сводка: восемь проверенных показателей');
foreach (array_slice($summaryOD->calls,1) as $call) {
    parse_str((string)parse_url($call[1],PHP_URL_QUERY),$query);
    verifyTemplate(str_contains($query['Condition'],"Организация_Key eq guid''$org''")
        && (isset($query['Period'])?$query['Period']==="datetime'2026-12-01T00:00:00'":$query['EndPeriod']==="datetime'2026-11-30T23:59:59'"),
        'Отбор организации и границы периода');
}
$articleA='54123456-9abc-4def-8123-456789ababab';
$articleB='55123456-9abc-4def-8123-456789ababab';
$articleC='56123456-9abc-4def-8123-456789ababab';
$cashRows=[
    ['Организация_Key'=>$org,'СтатьяДвиженияДенежныхСредств_Key'=>$articleA,'ПриходРасход'=>'Приход','СуммаУпрTurnover'=>'23.70'],
    ['Организация_Key'=>$org,'СтатьяДвиженияДенежныхСредств_Key'=>$articleB,'ПриходРасход'=>'StandardODATA.Приход','СуммаУпрTurnover'=>'6.30'],
    ['Организация_Key'=>$org,'СтатьяДвиженияДенежныхСредств_Key'=>$articleC,'ПриходРасход'=>'Расход','СуммаУпрTurnover'=>'-11.20'],
];
$articleLabels=[['Ref_Key'=>$articleA,'Description'=>'Тестовая статья А'],
    ['Ref_Key'=>$articleB,'Description'=>'Тестовая статья Б'],['Ref_Key'=>$articleC,'Description'=>'Тестовая статья В']];

foreach (['incoming'=>['30.000000',2],'outgoing'=>['11.200000',1]] as $direction=>[$sum,$n]) {
    $od=new TemplateFixture([['value'=>[$orgRow]],['value'=>$cashRows],['value'=>[$orgRow]],['value'=>$articleLabels]]);
    $cashReport=(new McpUppVerified(new OData($od,$cfg)))->execute('upp_cash_articles',$common+['direction'=>$direction],fn()=>null);
    $table=$cashReport['attachment']['tables'][0]??[];
    verifyTemplate($cashReport['status']==='ok'&&($table['source']??null)==='cash_flow_'.$direction
        &&$table['total_row']['СуммаУпрTurnover']===$sum&&count($table['rows'])===$n
        &&str_contains(rawurldecode($od->calls[1][1]),$org),'ДДС: '.$direction);
}
$kindA='57123456-9abc-4def-8123-456789ababab';
$kindB='58123456-9abc-4def-8123-456789ababab';
$materialProduct='59123456-9abc-4def-8123-456789ababab';
$materialUnit='60123456-9abc-4def-8123-456789ababab';
$stockUnit='61123456-9abc-4def-8123-456789ababab';
$classCfg=['project_purchase_classification'=>[$org=>[
    ['code'=>'099911','group'=>'materials','historical'=>false,'construction'=>false],
    ['code'=>'099912','group'=>'services','historical'=>false,'construction'=>false]]]]+$cfg;
$matReplies=[['value'=>[$orgRow]],['value'=>[$projectRow]],['value'=>[
    ['Ref_Key'=>$kindA,'Code'=>'099911','DeletionMark'=>false],
    ['Ref_Key'=>$kindB,'Code'=>'099912','DeletionMark'=>false]]],['value'=>[
    ['Организация_Key'=>$org,'Проект'=>$project,'Проект_Type'=>'StandardODATA.Catalog_Проекты',
        'СтоимостьTurnover'=>'23.70','НДСTurnover'=>'3.95','Номенклатура_Key'=>$materialProduct,'КоличествоTurnover'=>'2.25']]],
    ['value'=>[['Ref_Key'=>$materialProduct,'Description'=>'Демо позиция','ВидНоменклатуры_Key'=>$kindA,'IsFolder'=>false,
        'БазоваяЕдиницаИзмерения_Key'=>$materialUnit,'ЕдиницаХраненияОстатков_Key'=>$stockUnit]]],
    ['value'=>[['Ref_Key'=>$kindA,'Description'=>'Демо материал']]],
    ['value'=>[['Ref_Key'=>$materialUnit,'Description'=>'шт']]],
    ['value'=>[['Ref_Key'=>$stockUnit,'Description'=>'Упаковка','Коэффициент'=>'2.5','Owner'=>$materialProduct,
        'Owner_Type'=>'StandardODATA.Catalog_Номенклатура']]]];

$matOD=new TemplateFixture($matReplies);
$mat=(new McpUppVerified(new OData($matOD,$classCfg)))->execute('upp_project_purchases',$common+['project'=>$projectRow['Description'],'view'=>'materials'],fn()=>null);
$matTable=$mat['attachment']['tables'][0]??[];
verifyTemplate($mat['status']==='ok'&&($matTable['source']??null)==='purchases_by_project_product'
    &&($matTable['total_row']['СтоимостьTurnover']??null)==='23.7'
    &&str_contains(rawurldecode($matOD->calls[3][1]),$kindA)&&!str_contains(rawurldecode($matOD->calls[3][1]),$kindB)
    &&str_contains(rawurldecode($matOD->calls[3][1]),$org)&&str_contains(rawurldecode($matOD->calls[3][1]),$project),
    'Материалы: профиль, точные отборы и сумма');
$serviceProduct='62123456-9abc-4def-8123-456789ababab';
$groupReplies=$matReplies;
$groupReplies[3]['value'][]=['Организация_Key'=>$org,'Проект'=>$project,'Проект_Type'=>'StandardODATA.Catalog_Проекты',
    'СтоимостьTurnover'=>'10.00','НДСTurnover'=>'1.50','Номенклатура_Key'=>$serviceProduct,'КоличествоTurnover'=>'1'];
$groupReplies[4]['value'][]=['Ref_Key'=>$serviceProduct,'Description'=>'Демо услуга','ВидНоменклатуры_Key'=>$kindB,'IsFolder'=>false,
    'БазоваяЕдиницаИзмерения_Key'=>$materialUnit,'ЕдиницаХраненияОстатков_Key'=>$stockUnit];
$groupReplies[5]['value'][]=['Ref_Key'=>$kindB,'Description'=>'Демо услуга'];

$groupOD=new TemplateFixture($groupReplies);
$groups=(new McpUppVerified(new OData($groupOD,$classCfg)))->execute('upp_project_purchases',$common+['project'=>$projectRow['Description'],'view'=>'groups'],fn()=>null);
$groupTable=$groups['attachment']['tables'][0]??[];
verifyTemplate($groups['status']==='ok'&&count($groupTable['rows']??[])===2
    && in_array('Материалы',array_column($groupTable['rows'],'КатегорияЗакупок'),true)
    && in_array('Услуги',array_column($groupTable['rows'],'КатегорияЗакупок'),true)
    && ($groupTable['total_row']['СтоимостьTurnover']??null)==='33.7'
    && !str_contains(rawurldecode($groupOD->calls[3][1]),$kindA)
    && !str_contains(rawurldecode($groupOD->calls[3][1]),$kindB),
    'Все закупки: материалы и услуги, полный итог');
foreach ([$summary,$cashReport,$mat,$groups] as $report) {
    verifyTemplate(str_starts_with(Excel::create($report['attachment'],sys_get_temp_dir()),'PK'),'Сформирован XLSX шаблона');
}

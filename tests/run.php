<?php
declare(strict_types=1);
use Sib\Management\{Config,CurlTransport,OData,Queue,ReportRequest,Tools,Transport};

foreach (['Config','Transport','OData','Report','Tools','CapabilityGate','DocumentCatalog','DocumentReport','ReportRequest','ManagedReport','Queue','Diagnostics'] as $name) {
    require __DIR__ . '/../module/ooosib.management/lib/' . $name . '.php';
}
final class FakeTransport implements Transport
{
    public array $requests = [];
    public array $responses = [];
    public function json(string $method,string $url,array $headers,?array $body=null,?array $basic=null): array
    {
        $this->requests[] = compact('method','url','headers','body','basic');
        if (!$this->responses) { throw new RuntimeException('Unexpected mocked request'); }
        return array_shift($this->responses);
    }
}
$count = 0;
function check(bool $ok, string $test): void
{
    global $count;
    if (!$ok) { throw new RuntimeException('FAIL ' . $test); }
    $count++; echo "PASS $test\n";
}
function rejects(callable $fn, string $test): void
{
    try { $fn(); } catch (Throwable) { check(true,$test); return; }
    check(false,$test);
}
$cfg = ['base_url'=>'https://1c.example.invalid/upp/odata/standard.odata','username'=>'read','password'=>'fake','max_rows'=>2,
    'sources'=>['sales'=>[
        'entity'=>'Document_Test','description'=>'Synthetic test, not real UPP metadata',
        'fields'=>['Date'=>'date','Amount'=>'number','Name'=>'string','Org_Key'=>'guid','Posted'=>'bool'],
        'filter_fields'=>['Date','Name','Org_Key','Posted'],'required_filters'=>['Date'],'sum_fields'=>['Amount'],'order_by'=>['Date','Org_Key']
    ]]];
$http = new FakeTransport();
$odata = new OData($http,$cfg);
$exact = CurlTransport::decodeOData('{"value":[{"Amount":123456789012345.123456,"text":"value 1.25, escaped \\"quote\\"","Exponent":1.2e-8,"Small":0.1,"Integer":7}]}');
check($exact['value'][0]['Amount']==='123456789012345.123456' && $exact['value'][0]['Exponent']==='1.2e-8' &&
    $exact['value'][0]['Small']==='0.1' && $exact['value'][0]['Integer']===7 &&
    $exact['value'][0]['text']==='value 1.25, escaped "quote"','OData JSON decimals preserve original precision');
check(Config::allowed(['enabled'=>true,'allowed_users'=>[7]],7),'authorized user');
check(Config::portalServerVars(['bitrix'=>['base_url'=>'https://bitrix.example.invalid:8443/portal']]) === [
    'SERVER_NAME'=>'bitrix.example.invalid','HTTP_HOST'=>'bitrix.example.invalid:8443',
    'SERVER_PORT'=>'8443','HTTPS'=>'on','REQUEST_SCHEME'=>'https',
],'CLI file links use trusted HTTPS host and port');
check(Config::portalServerVars([]) === [],'legacy config leaves CLI origin unchanged');
rejects(fn()=>Config::portalServerVars(['bitrix'=>['base_url'=>'http://unsafe.example.invalid/']]),'CLI origin requires HTTPS');
check(!Config::allowed(['enabled'=>false,'allowed_users'=>[7]],7),'disabled module denies');
check(!Config::allowed(['enabled'=>true,'allowed_users'=>['7']],7),'strict ID type');
$emptyEnv = file_get_contents(__DIR__.'/../.env.example');
check(is_string($emptyEnv) && !Config::fromEnvText($emptyEnv)['enabled'], 'empty environment keeps integration disabled');
$fakeEnv = str_replace(
    ['SIB_ENABLED=false','BITRIX_BASE_URL=','BITRIX_DOCUMENT_ROOT=','BITRIX_ALLOWED_USER_IDS=',
     'AI_STAR_BASE_URL=','AI_STAR_MODEL_ID=','AI_STAR_API_KEY=','AI_ALLOW_DATA_TO_AI=false',
     'UPP_ODATA_BASE_URL=','UPP_ODATA_USERNAME=','UPP_ODATA_PASSWORD='],
    ['SIB_ENABLED=true','BITRIX_BASE_URL=https://bitrix.example.invalid',
     'BITRIX_DOCUMENT_ROOT=/var/www/test','BITRIX_ALLOWED_USER_IDS=7,8',
     'AI_STAR_BASE_URL=https://ai.example.invalid/v1','AI_STAR_MODEL_ID=fake-model',
     'AI_STAR_API_KEY=fake-test-key','AI_ALLOW_DATA_TO_AI=true',
     'UPP_ODATA_BASE_URL=https://odata.example.invalid/standard.odata',
     'UPP_ODATA_USERNAME=fake-reader','UPP_ODATA_PASSWORD=fake-password'], $emptyEnv);
$fakeProfile = ['sources'=>['fake'=>['entity'=>'Document_Test','fields'=>['Ref_Key'=>'guid']]],'virtual_sources'=>[]];
$envCfg = Config::fromEnvText($fakeEnv,$fakeProfile);
check($envCfg['enabled'] && $envCfg['allowed_users'] === [7,8] &&
    $envCfg['ai']['model'] === 'fake-model' && $envCfg['odata']['sources'] === $fakeProfile['sources'],
    'fictional environment maps to enabled configuration');
check(Config::fromEnvText(str_replace('AI_STAR_API_KEY=fake-test-key','AI_STAR_API_KEY=',$fakeEnv),$fakeProfile)['enabled'],
    'local reports remain enabled without an AI API key');
check(Config::fromEnvText($fakeEnv,[])['enabled'], 'generic metadata route does not require the old profile');
rejects(fn()=>Config::fromEnvText($fakeEnv."\nUNKNOWN_FIELD=x"), 'reject unknown environment variables');
rejects(fn()=>Config::fromEnvText(str_replace('BITRIX_ALLOWED_USER_IDS=7,8','BITRIX_ALLOWED_USER_IDS=7,7',$fakeEnv)),
    'reject duplicate allowed user IDs');
check(Config::allowed($envCfg,7) && Config::allowed($envCfg,8) && !Config::allowed($envCfg,9),
    'The shared module allowlist permits only configured users');
$envPath = tempnam(sys_get_temp_dir(),'sib-env-test-');
$profilePath = tempnam(sys_get_temp_dir(),'sib-profile-test-');
try {
    file_put_contents($profilePath,json_encode($fakeProfile,JSON_THROW_ON_ERROR));
    file_put_contents($envPath,str_replace('UPP_SOURCES_FILE=','UPP_SOURCES_FILE='.$profilePath,$fakeEnv));
    chmod($envPath,0600); chmod($profilePath,0600);
    check(Config::fromEnvFile($envPath)['enabled'], 'restricted fictional environment and profile load from files');
    chmod($envPath,0644);
    rejects(fn()=>Config::fromEnvFile($envPath), 'reject environment file readable by other users');
} finally {
    unlink($envPath); unlink($profilePath);
}
rejects(fn()=>Config::url('https://a.example/?redirect=x'),'reject URL with query');
rejects(fn()=>Config::url('http://a.example/'),'reject plain HTTP by default');
rejects(fn()=>Config::url('https://user:pass@a.example/'),'reject embedded credentials');
rejects(fn()=>OData::identifier('../x'),'reject arbitrary path');
$period = [['field'=>'Date','op'=>'ge','value'=>'2026-01-01T00:00:00'],['field'=>'Date','op'=>'lt','value'=>'2026-02-01T00:00:00']];
$filters = [...$period,['field'=>'Name','op'=>'eq','value'=>"O'Brien"],['field'=>'Org_Key','op'=>'eq','value'=>'12345678-9abc-4def-8123-456789abcdef'],['field'=>'Posted','op'=>'eq','value'=>true]];
$http->responses[] = ['value'=>[['Amount'=>'100.50','Name'=>'Test','Secret'=>'DO NOT SEND']]];
$r = $odata->read('sales',['Amount','Name'],$filters,1);
$req = $http->requests[0];
parse_str((string)parse_url($req['url'],PHP_URL_QUERY),$query);
check($req['method']==='GET' && $req['body']===null,'1C is GET only');
check($query['$select']==='Amount,Name' && $query['$top']==='2','bounded selected fields');
check(str_contains($query['$filter'],"Name eq 'O''Brien'"),'OData apostrophe escaped');
check(str_contains($query['$filter'],"Date ge datetime'2026-01-01T00:00:00'"),'typed date filter');
check(str_contains($query['$filter'],"Org_Key eq guid'12345678-9abc-4def-8123-456789abcdef'") && str_contains($query['$filter'],'Posted eq true'),'typed GUID and boolean');
check(!array_key_exists('Secret',$r['rows'][0]),'server-returned unselected field stripped');
rejects(fn()=>$odata->read('unknown',['Amount'],$period),'deny unknown source');
rejects(fn()=>$odata->read('sales',['Secret'],$period),'deny unknown field');
rejects(fn()=>$odata->read('sales',['Amount'],[],1),'require period filter');
rejects(fn()=>$odata->read('sales',['Amount'],[...$period,['field'=>'Name','op'=>'eq or','value'=>'x']],1),'deny raw filter operator');
rejects(fn()=>$odata->read('sales',['Amount'],[['field'=>'Date','op'=>'ge','value'=>'2026-02-31T00:00:00']],1),'reject invalid date');
$http->responses[] = ['value'=>[['Amount'=>'0.1'],['Amount'=>'0.2']]];
$r = $odata->total('sales','Amount',$period);
check($r['total']==='0.300000' && !$r['partial'],'decimal total without float rounding');
$http->responses[] = ['value'=>[['Amount'=>'1'],['Amount'=>'2'],['Amount'=>'3']]];
$r = $odata->total('sales','Amount',$period);
check($r['total']===null && $r['partial'],'never sum truncated collection');
$http->responses[] = ['d'=>['results'=>[['Amount'=>'1']],'__next'=>'http://other.invalid']];
$r = $odata->total('sales','Amount',$period);
check($r['partial'] && $r['total']===null,'no follow arbitrary next link / incomplete total');
$http->responses[] = ['value'=>[['Amount'=>'1','Name'=>'=1+1']]];
$tools = new Tools($odata,false);
$r = $tools->run('read_rows',['source'=>'sales','fields'=>['Amount','Name'],'filters'=>$period,'limit'=>1]);
check($r['table_id']==='table_1' && isset($tools->run('export_table',['table_id'=>'table_1'])['error']),'file export requires explicit request');
$http->responses[] = ['value'=>[['Amount'=>'1']]];
$tools = new Tools($odata,true);
$r = $tools->run('read_rows',['source'=>'sales','fields'=>['Amount'],'filters'=>$period,'limit'=>1]);
check($tools->run('export_table',['table_id'=>$r['table_id']])['status']==='prepared' && $tools->attachment()['tables'][0]['rows'][0]['Amount']==='1','export existing table only');
check(isset($tools->run('export_table',['table_id'=>'fake'])['error']),'unknown export ID denied');
check(isset($tools->run('delete_data',[])['error']),'unknown AI tool denied');
// The actual UPP metadata-derived profile. Responses below are synthetic, not live 1C results.
$profile = json_decode(file_get_contents(__DIR__.'/../config/upp13.sources.json'),true,512,JSON_THROW_ON_ERROR);
check(count($profile['sources'])===37 && count($profile['virtual_sources'])===35,'UPP profile includes the document catalogue and period sources');
$virtualHttp = new FakeTransport();
$v = new OData($virtualHttp,array_replace($cfg,$profile));
$vt = new Tools($v,true);
check(isset($vt->run('list_sources',[])['virtual_sources']['sales_by_org']),'discover real register aliases');
$org = '12345678-9abc-4def-8123-456789abcdef';
$orgFilter = [['field'=>'Организация_Key','op'=>'eq','value'=>$org]];
$virtualHttp->responses[] = ['value'=>[['Организация_Key'=>$org,'СтоимостьTurnover'=>'150.25','Secret'=>'hidden']]];
$r = $v->readVirtual('sales_by_org',['Организация_Key','СтоимостьTurnover'],$orgFilter,'2026-07-01','2026-07-31',2);
$req = $virtualHttp->requests[0];
$path = rawurldecode((string)parse_url($req['url'],PHP_URL_PATH));
parse_str((string)parse_url($req['url'],PHP_URL_QUERY),$vq);
check($req['method']==='GET' && $req['body']===null && str_ends_with($path,'/AccumulationRegister_Продажи/Turnovers'),'GET turnovers without path arguments');
check($vq['StartPeriod']==="datetime'2026-07-01T00:00:00'" && $vq['EndPeriod']==="datetime'2026-07-31T23:59:59'",'explicit turnover period in query');
check($vq['Dimensions']==="'Организация'" && $vq['Condition']==="'Организация_Key eq guid''".$org."'''",'fixed dimensions and typed escaped condition');
check(str_contains($req['url'],'%20eq%20') && !str_contains($req['url'],'+'),'1C filter spaces use RFC3986 encoding');
check($vq['$select']==='Организация_Key,СтоимостьTurnover' && $vq['$top']==='3' && !isset($r['rows'][0]['Secret']),'bounded virtual fields and response');
check($r['period']['end_inclusive']==='2026-07-31' && !$r['partial'],'virtual period surfaced');
$virtualHttp->responses[] = ['d'=>['results'=>[['СуммаУпрBalance'=>'55.10']],'__next'=>'https://unexpected.invalid']];
$r = $vt->run('read_virtual',['source'=>'cash_balance','fields'=>['СуммаУпрBalance'],'filters'=>[],'start'=>'','end'=>'2026-08-01','limit'=>2]);
$url = $virtualHttp->requests[1]['url'];
$path = rawurldecode((string)parse_url($url,PHP_URL_PATH));
parse_str((string)parse_url($url,PHP_URL_QUERY),$balanceQuery);
check(str_ends_with($path,'/AccumulationRegister_ДенежныеСредства/Balance')
    && $balanceQuery['Period']==="datetime'2026-08-01T00:00:00'"
    && !isset($balanceQuery['Condition']),'balance at explicit start of day with no unused filter');
check($r['partial'] && count($virtualHttp->requests)===2,'next link never followed for virtual data');
check($vt->run('export_table',['table_id'=>$r['table_id']])['partial'] && $vt->attachment()['tables'][0]['period']['as_of_start_of_day']==='2026-08-01','virtual Excel preserves period and partial flag');
rejects(fn()=>$v->readVirtual('sales_by_org',['Private'],[],'2026-07-01','2026-07-31',1),'deny virtual unknown field');
rejects(fn()=>$v->readVirtual('sales_by_org',['СтоимостьTurnover'],[],'2026-02-31','2026-07-31',1),'reject invalid virtual dates');
rejects(fn()=>$v->readVirtual('sales_by_org',['СтоимостьTurnover'],[],'2024-07-01','2026-07-31',1),'reject excessive period');
rejects(fn()=>$v->readVirtual('cash_balance',['СуммаУпрBalance'],[],'2026-07-01','2026-07-31',1),'balance cannot carry start date');
rejects(fn()=>$v->readVirtual('sales_by_org',['СтоимостьTurnover'],[['field'=>'Организация_Key','op'=>'eq','value'=>"x' or true"]],'2026-07-01','2026-07-31',1),'reject condition injection');
rejects(fn()=>$v->readVirtual('sales_by_org',['СтоимостьTurnover'],[['field'=>'Организация_Key','op'=>'ne','value'=>$org]],'2026-07-01','2026-07-31',1),'deny unapproved virtual filter operator');
$bad = $profile;
$bad['virtual_sources']['sales_by_org']['function']='Post';
rejects(fn()=>(new OData($virtualHttp,array_replace($cfg,$bad)))->readVirtual('sales_by_org',['СтоимостьTurnover'],[],'2026-07-01','2026-07-31',1),'deny any write function even if misconfigured');
check(count($virtualHttp->requests)===2,'all invalid virtual requests rejected before transport');
$lookupHttp = new FakeTransport();
$lookup = new OData($lookupHttp,array_replace($cfg,$profile));
$company = ['Ref_Key'=>$org,'Description'=>'Тест Ёлка ООО'];
$other = ['Ref_Key'=>'22345678-9abc-4def-8123-456789abcdef','Description'=>'Ёлка Сервис ООО'];
$lookupHttp->responses[] = ['value'=>[$company,$other]];
$resolved = $lookup->resolveName('organizations',' ООО «ТЕСТ Елка» ');
check($resolved['status']==='resolved' && $resolved['match']['ref_key']===$org,'case, punctuation, legal forms and е/ё normalize');
parse_str((string)parse_url($lookupHttp->requests[0]['url'],PHP_URL_QUERY),$lookupQuery);
check(str_contains($lookupQuery['$filter'],'DeletionMark eq false') && $lookupQuery['$top']==='3',
    'names use server-side deletion filter and limited page');
$lookupHttp->responses[] = ['value'=>[$company,$other]];
check($lookup->resolveName('organizations','ёлка')['status']==='ambiguous','multiple partial directory matches require clarification');
$lookupHttp->responses[] = ['value'=>[]];
$lookupHttp->responses[] = ['value'=>[['Ref_Key'=>$org,'Description'=>'Светотехника АО']]];
check($lookup->resolveName('organizations','светотхеника')['status']==='resolved','transposed letters resolved from bounded fallback');
$lookupHttp->responses[] = ['value'=>[$company,$other],'odata.nextLink'=>'https://unexpected.invalid'];
$lookupHttp->responses[] = ['value'=>[$other]];
$lookupHttp->responses[] = ['value'=>[]];
check($lookup->resolveName('products','ёлка')['status']==='refine','repeated page cannot resolve ambiguity');
parse_str((string)parse_url($lookupHttp->requests[5]['url'],PHP_URL_QUERY),$nextQuery);
check(($nextQuery['$skip']??null)==='2' && str_contains($nextQuery['$filter'],'IsFolder eq false'),'bounded stable paging excludes groups');
$lookupHttp->responses[] = ['value'=>[$company]];
$labelled = $lookup->addReferenceLabels(['rows'=>[['Организация_Key'=>$org]]]);
check($labelled['rows'][0]['Организация_Key_Название']===$company['Description'],'reverse lookup adds a label and keeps raw key');
check($lookup->resolveRefs('organizations',[$org])[$org]===$company['Description']
    && count($lookupHttp->requests)===8,'reverse lookup cache avoids repeated network calls');
$lookupHttp->responses[] = ['value'=>[$other,$company],'odata.nextLink'=>'https://unexpected.invalid'];
$lookupHttp->responses[] = ['value'=>[$company]];
$lookupHttp->responses[] = ['value'=>[$company]];
check(($lookup->resolveName('projects','ТЕСТ ЁЛКА ООО')['match']['ref_key']??null)===$org,
    'unique exact title resolves even when substring pages are incomplete');
$fullOrgHttp=new FakeTransport();
$fullOrgHttp->responses=[['value'=>[]],['value'=>[
    ['Ref_Key'=>$org,'Description'=>'ТТ','НаименованиеПолное'=>'Общество с ограниченной ответственностью «Титан»'],
]]];
$fullOrg=new OData($fullOrgHttp,array_replace($cfg,$profile));
check(($fullOrg->resolveAccountingOrganization('ООО «Титан»')['match']['ref_key']??null)===$org
    && !str_contains(rawurldecode($fullOrgHttp->requests[1]['url']),'НаименованиеПолное eq'),
    'Accounting organization exact full-title fallback uses bounded reads without the unsupported server predicate');
check($lookup->methodology('warehouse_balance')!==null && $lookup->methodology('cash_balance')!==null,
    'unreconciled slices carry a methodology note');
check($lookup->methodology('sales_by_org',['start'=>'2026-11-01','end_inclusive'=>'2026-11-07'],[],['СтоимостьTurnover'])===null,
    'only reconciled turnover scope suppresses the warning');
$proofProfile = $profile;
$proofProfile['virtual_sources']['purchases_by_supplier']['reconciliation']['organization_scope']['ref_key'] = $org;
$proofApi = new OData(new FakeTransport(),array_replace($cfg,$proofProfile));
$proofPeriod = ['start'=>'2026-11-01','end_inclusive'=>'2026-11-07'];
check($proofApi->methodology('purchases_by_supplier',$proofPeriod,$orgFilter,['СтоимостьTurnover','НДСTurnover'])===null,
    'control organization and exact report period remove the unreconciled note for proven fields');
check($lookup->methodology('purchases_by_supplier',$proofPeriod,$orgFilter,['СтоимостьTurnover'])!==null
    && $proofApi->methodology('purchases_by_supplier',$proofPeriod,[],['СтоимостьTurnover'])!==null
    && $proofApi->methodology('purchases_by_supplier',$proofPeriod,$orgFilter,['КоличествоTurnover'])!==null,
    'unbound organization, missing filter and unproven fields retain the note');
check(str_contains($lookup->methodology('free_stock') ?? '','Расхождение'),
    'known report metric discrepancy remains visible');
$cappedHttp = new FakeTransport();
$cappedHttp->responses[] = ['value'=>[['СтоимостьTurnover'=>'17'],['СтоимостьTurnover'=>'18'],['СтоимостьTurnover'=>'19']]];
$cappedTools = new Tools(new OData($cappedHttp,array_replace($cfg,$profile)));
$capped = $cappedTools->run('read_virtual',['source'=>'sales_by_org','fields'=>['СтоимостьTurnover'],'filters'=>[],
    'start'=>'2026-11-01','end'=>'2026-11-07','limit'=>1000]);
parse_str((string)parse_url($cappedHttp->requests[0]['url'],PHP_URL_QUERY),$cappedQuery);
check($cappedQuery['$top']==='3' && $capped['partial'] && $capped['row_count']===2,
    'AI limit is capped to the server profile without losing completeness status');
check(isset($cappedTools->run('summarize_table',['table_id'=>$capped['table_id'],'fields'=>['СтоимостьTurnover']])['error'])
    && !str_contains($cappedTools->answerFromEvidence()['text'],'итог:'),'a partial virtual table cannot produce a displayed monetary total');
$failedTools = new Tools(new OData(new FakeTransport(),array_replace($cfg,$profile)));
$failedTools->run('read_virtual',['source'=>'sales_by_org','fields'=>['СтоимостьTurnover'],'filters'=>[],
    'start'=>'2026-11-01','end'=>'2026-11-07','limit'=>2]);
check($failedTools->noDataAfterFailure(),'failed report is tracked separately from recovered reads');
$proofTools = new Tools(new OData($proofTransport=new FakeTransport(),array_replace($cfg,$proofProfile)));
$proofTransport->responses[] = ['value'=>[['СтоимостьTurnover'=>'0.10'],['СтоимостьTurnover'=>'0.20']]];
$tableArgs = ['source'=>'purchases_by_supplier','fields'=>['СтоимостьTurnover'],'filters'=>$orgFilter,
    'start'=>'2026-11-01','end'=>'2026-11-07','limit'=>2];
$table=$proofTools->run('read_virtual',$tableArgs);
$sum=$proofTools->run('summarize_table',['table_id'=>$table['table_id'],'fields'=>['СтоимостьTurnover']]);
check($sum['amounts']['СтоимостьTurnover']==='0.3' && str_contains($proofTools->answerFromEvidence()['text'],'итог: 0,30 руб.'),
    'PHP renders only a decimal sum of approved complete RUB rows');
check(isset($proofTools->run('summarize_table',['table_id'=>$table['table_id'],'fields'=>['КоличествоTurnover']])['error']),
    'PHP cannot aggregate quantities across unknown units');
$unverifiedCurrency=$proofProfile;
$unverifiedCurrency['virtual_sources']['purchases_by_supplier']['aggregation_currency']='USD';
$noRub = new Tools(new OData($noRubTransport=new FakeTransport(),array_replace($cfg,$unverifiedCurrency)));
$noRubTransport->responses[]=['value'=>[['СтоимостьTurnover'=>'19']]];
$table=$noRub->run('read_virtual',$tableArgs);
check(isset($noRub->run('summarize_table',['table_id'=>$table['table_id'],'fields'=>['СтоимостьTurnover']])['error']),
    'undeclared unified RUB currency blocks aggregation');
$proofTransport->responses[] = ['value'=>[]];
$emptyTable=$proofTools->run('read_virtual',$tableArgs);
check(isset($proofTools->run('summarize_table',['table_id'=>$emptyTable['table_id'],'fields'=>['СтоимостьTurnover']])['error']) &&
    str_contains($proofTools->answerFromEvidence()['text'],'Нулевой итог не подтверждён'),'empty OData collection is not zero');
$compareHttp = new FakeTransport();
$compare = new Tools(new OData($compareHttp,array_replace($cfg,$profile)),true);
$compare->requireComparison('Сравни ноябрь этого года с аналогичным месяцем прошлого года и выгрузи в Excel',new DateTimeImmutable('2026-12-23'));
check(str_contains($compare->plannedMonthInstructions(),'2025-11-30') &&
    str_contains($compare->plannedMonthInstructions(),'2026-11-01'),'PHP pins both full months for the requested year-over-year comparison');
$monthly = $compare->standardMonthlySales('Покажи продажи Тестовой организации за ноябрь этого года, сравни их с аналогичным месяцем прошлого года и выгрузи в Excel');
check(($monthly['organization_name'] ?? null)==='Тестовой организации' &&
    $monthly['fields']===['СтоимостьTurnover','НДСTurnover'] &&
    $compare->standardMonthlySales('Покажи продажи Тестовой организации за ноябрь этого года, сравни их с аналогичным месяцем прошлого года, только по проекту')===null,
    'standard monthly sales route preserves the accepted scope and defers more complex wording');
$compareHttp->responses[] = ['value'=>[['СтоимостьTurnover'=>'19.20','НДСTurnover'=>'1.00']]];
$compareHttp->responses[] = ['value'=>[['СтоимостьTurnover'=>'12.80','НДСTurnover'=>'0.00']]];
$common = ['source'=>'sales_by_org','fields'=>['СтоимостьTurnover','НДСTurnover'],'filters'=>$orgFilter,'limit'=>2];
$newTable = $compare->run('read_virtual',$common+['start'=>'2026-11-01','end'=>'2026-11-30']);
$oldTable = $compare->run('read_virtual',$common+['start'=>'2025-11-01','end'=>'2025-11-30']);
check(isset($compare->run('export_table',['table_id'=>$newTable['table_id']])['error']) && $compare->attachment()===null,
    'comparative Excel request rejects plain one-period export');
$plan = ['table_ids'=>[$newTable['table_id'],$oldTable['table_id']],'comparison'=>[
    'current_table_id'=>$newTable['table_id'],'previous_table_id'=>$oldTable['table_id'],
    'mode'=>'totals','fields'=>['СтоимостьTurnover','НДСTurnover']]];
$created = $compare->run('compose_report',$plan);
$both = $compare->attachment();
$answer = $compare->answerFromEvidence();
check($created['comparison_rows']===2 && count($both['tables'])===2 &&
    $both['comparison']['rows'][0]['change']==='6.400000' && $both['comparison']['rows'][0]['ratio']==='0.50000000' &&
    str_contains($answer['text'],'50,0%') && str_contains($answer['text'],'6,40') && str_contains($answer['text'],'НДС — 1,00'),
    'comparative text and attachment share one PHP decimal change calculation');
$zeroReport = $both;
$zeroReport['comparison']['rows'][0] = array_replace($both['comparison']['rows'][0],\Sib\Management\Report::delta('6.40','0'));
check($both['comparison']['rows'][1]['ratio']===null &&
    str_contains(implode("\n",\Sib\Management\Report::comparisonText($zeroReport)),'нулевой базе'),
    'actual zero baseline has an absolute change but no percentage');
$emptyDelta = \Sib\Management\Report::delta('9.9',null);
check($emptyDelta['previous']===null && $emptyDelta['change']===null && $emptyDelta['ratio']===null,
    'missing baseline is not replaced with zero');
$different = $both['tables'][1];
$different['filters']['conditions'] = [];
rejects(fn()=>\Sib\Management\Report::compare($both['tables'][0],$different,['СтоимостьTurnover'],true),
    'different organization scope cannot be compared');
$wrongMonth=$both['tables'][1];
$wrongMonth['period']=['start'=>'2025-10-01','end_inclusive'=>'2025-10-31'];
rejects(fn()=>\Sib\Management\Report::compare($both['tables'][0],$wrongMonth,['СтоимостьTurnover'],true),
    'year-over-year comparison checks matching calendar boundaries');
$partialTable = $both['tables'][0]; $partialTable['partial']=true;
$noChange=\Sib\Management\Report::compare($partialTable,$both['tables'][1],['СтоимостьTurnover'],true);
check($noChange['rows']===[] && $noChange['warnings']!==[],'no change is calculated for truncated input');
$oneCallHttp = new FakeTransport();
$oneCallHttp->responses[] = ['value'=>[['СтоимостьTurnover'=>'19.20','НДСTurnover'=>'1.00']]];
$oneCallHttp->responses[] = ['value'=>[['СтоимостьTurnover'=>'12.80','НДСTurnover'=>'0.00']]];
$oneCall = new Tools(new OData($oneCallHttp,array_replace($cfg,$profile)),true);
$oneCall->requireComparison('Сравни ноябрь этого года с аналогичным месяцем прошлого года',new DateTimeImmutable('2026-12-23'));
$twoPeriods = $oneCall->run('compare_virtual',['source'=>'sales_by_org','fields'=>['СтоимостьTurnover'],
    'filters'=>$orgFilter,'mode'=>'totals']);
check(($twoPeriods['comparison_rows'] ?? 0)===2 && $oneCall->attachment()['comparison']['rows'][0]['change']==='6.400000'
    && $oneCall->attachment()['comparison']['rows'][0]['ratio']==='0.50000000',
    'one comparison tool reads both periods and prepares the verified decimal report');
$dir = sys_get_temp_dir() . '/sib-queue-test-' . bin2hex(random_bytes(6));
mkdir($dir,0700);
try {
    $q = new Queue($dir);
    $lock = $q->lock('worker',true);
    check(is_resource($lock),'single worker lock');
    $q->saveReportState(5,9,10,20,['domain'=>'sales','resolved'=>['fixture'=>'must not persist']]);
    $q->saveReportState(5,9,10,19,['domain'=>'cash']);
    check($q->reportState(5,9,10,21)===['domain'=>'sales'] && $q->reportState(5,9,10,20)===null
        && $q->reportState(6,9,10,21)===null && $q->reportState(5,9,11,21)===null,'context only for an older request in the same private dialogue');
    $q->resetReportState(5,9,10,22);
    $q->saveReportState(5,9,10,21,['domain'=>'cash']);
    check($q->reportState(5,9,10,23)===null,'reset clears context and cannot be undone by an older queued job');
    check($q->enqueue(1,7,9) && !$q->enqueue(1,7,9),'deduplicate incoming message ID');
    check($q->enqueue(2,7,9),'second request');
    $j = $q->next();
    check($j['state']==='running' && $j['id']===1,'FIFO claim');
    $q->recover();
    $j = $q->next();
    check($j['id']===1 && $j['attempts']===2,'restart retries unfinished processing');
    $j = $q->transition($j,'sending');
    $q->recover();
    $s = json_decode(file_get_contents($dir.'/job-1.json'),true);
    check($s['state']==='uncertain','restart does not automatically duplicate delivery');
    $j = $q->next(); $j = $q->transition($j,'sending'); $q->transition($j,'done');
    check($q->next()===null,'finished messages not retried');
    fclose($lock);
} finally {
    foreach (glob($dir.'/*') ?: [] as $f) { unlink($f); }
    rmdir($dir);
}
require __DIR__ . '/pull.php';
require __DIR__ . '/queue_parallel.php';
echo "TOTAL $count tests passed\n";

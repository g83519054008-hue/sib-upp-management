<?php
declare(strict_types=1);
namespace Sib\Management;

/** Bounded paging for 1C document headers. No financial total is inferred from incomplete pages. */
final class DocumentReport
{
    private const PAGE=100;
    private const MAX_RESULT=1200;
    private const MAX_OFFSET=10000;
    private const FILTERS=['organizations'=>'Организация_Key','counterparties'=>'Контрагент_Key',
        'contracts'=>'ДоговорКонтрагента_Key','warehouses'=>'Склад_Key','departments'=>'Подразделение_Key',
        'products'=>'Номенклатура_Key','projects'=>'Проект_Key','cash_articles'=>'СтатьяДвиженияДенежныхСредств_Key'];
    private const GROUPS=['organizations'=>'Организация_Key','parties'=>'Контрагент_Key','contracts'=>'ДоговорКонтрагента_Key'];
    private const ORDER_DATE_FIELDS=['shipment'=>'ДатаОтгрузки','receipt'=>'ДатаПоступления',
        'payment'=>'ДатаОплаты','closure'=>'ДатаЗакрытияЗаказа'];

    public function __construct(private OData $odata,private Tools $tools) {}

    public function answer(array $request,callable $guard): array
    {
        $reply=static fn(string $text,array $state,string $kind='clarification'): array=>
            ['text'=>$text,'attachment'=>null,'report_state'=>$state,'context_kind'=>$kind];
        $aliases=$request['document_sources'] ?? [];
        if ($aliases===[]) {
            return $reply('Укажите вид документов: поступление товаров и услуг, реализация, платежи, производственные или складские документы.',$request);
        }
        if ($request['period']===null) { return $reply('Укажите период для списка документов. Можно написать «за этот год».',$request); }
        if (($request['compare_requested'] ?? false)) {
            return $reply('Для сравнения выберите показатель, например оборот закупок или продаж. Этот запрос формирует реестр заголовков документов за один период.',$request);
        }
        if (($request['page_requested'] ?? false) && ($request['offsets'] ?? [])===[]) {
            return $reply('Следующей страницы для этого списка нет.',$request);
        }
        $scope=[];
        foreach ($request['scopes'] as $name=>$value) {
            $guard();
            if (!isset(self::FILTERS[$name])) { return $reply('Запрошенный отбор недоступен для реестра документов.',$request); }
            $resolved=$this->tools->run('resolve_name',['source'=>$name,'name'=>$value]);
            if (($resolved['status'] ?? '')!=='resolved') {
                if (($resolved['candidates'] ?? [])!==[]) {
                    $request['choice']=['catalog'=>$name,'names'=>array_values(array_unique(array_column($resolved['candidates'],'name')))];
                }
                return $reply($this->tools->clarification() ?? $resolved['error'] ?? 'Не удалось однозначно определить отбор.',
                    $request,isset($resolved['error'])?'none':'clarification');
            }
            $scope[$name]=$resolved['match'];
        }
        unset($request['choice']);
        $trade=$request['trade_rows']??(isset($request['purchase_rows'])
            ?['source'=>'purchase_receipt']+$request['purchase_rows']:null);
        if ($trade!==null) { return $this->tradeRows($request,$scope,$trade,$guard); }
        if (isset($request['shift_rows'])) { return $this->shiftRows($request,$scope,$guard); }
        if (isset($request['order_closure_link'])) { return $this->linkedClosure($request,$scope,$guard); }
        $documentTypes=$this->odata->describe();
        $reportTables=[]; $warnings=[]; $continuations=[]; $failures=[];
        $count=0; $unavailable=false;
        $until=hrtime(true)+45_000_000_000;
        $max=min(self::MAX_RESULT,$request['limit'] ?? self::MAX_RESULT);
        $offsets=$request['offsets'] ?? [];
        $dateField=self::ORDER_DATE_FIELDS[$request['order_date_basis'] ?? ''] ?? 'Date';
        foreach ($aliases as $alias) {
            if ($offsets!==[] && !isset($offsets[$alias])) { continue; }
            $title=Report::sourceName($alias);
            $definition=$documentTypes[$alias] ?? null;
            if ($definition===null || !($definition['document_collection'] ?? false)) {
                $warnings[]=$title.' — источник не настроен или не опубликован.';
                $failures[]='document_source_unavailable';
                $unavailable=true;
                continue;
            }
            $fields=array_keys(array_diff_key($definition['fields'],array_flip(['СуммаВключаетНДС','УчитыватьНДС'])));
            if (in_array($request['detail'],['products','warehouses','projects','departments','deals','days'],true) ||
                (isset(self::GROUPS[$request['detail']??'']) && !isset($definition['fields'][self::GROUPS[$request['detail']]]))) {
                $warnings[]=$title.' — в заголовке нет запрошенного разреза.';
                $failures[]='document_group_unsupported';
                $unavailable=true;
                continue;
            }
            if ($dateField!=='Date' && (!in_array($dateField,OData::orderDateFields($alias),true)
                || !in_array($dateField,$definition['filter_fields'],true))) {
                $warnings[]=$title.' — этот отбор по дате недоступен.';
                $failures[]='document_date_unsupported';
                $unavailable=true;
                continue;
            }
            [$start,$end]=$request['period'];
            $filters=[['field'=>$dateField,'op'=>'ge','value'=>$start.'T00:00:00'],
                ['field'=>$dateField,'op'=>'le','value'=>$end.'T23:59:59'],['field'=>'DeletionMark','op'=>'eq','value'=>false]];
            if (isset($request['posted'])) { $filters[]=['field'=>'Posted','op'=>'eq','value'=>$request['posted']]; }
            $expected=[];
            foreach ($scope as $name=>$match) {
                $field=self::FILTERS[$name];
                if ($field==='Склад_Key' && isset($definition['fields']['СкладОтправитель_Key'],$definition['fields']['СкладПолучатель_Key'])) {
                    $field='warehouse_any';
                }
                if ($field!=='warehouse_any' && !in_array($field,$definition['filter_fields'],true)) {
                    $warnings[]=$title.' — в заголовке недоступен отбор «'.Report::sourceName($name).'».';
                    $failures[]='document_filter_unsupported';
                    $unavailable=true;
                    continue 2;
                }
                $filters[]=['field'=>$field,'op'=>'eq','value'=>$match['ref_key']];
                $expected[$field]=$match['ref_key'];
            }
            $this->odata->requireReportScope($expected);
            $skip=$offsets[$alias] ?? 0;
            if ($count>=$max || hrtime(true)>=$until) {
                $warnings[]=$title.' — чтение отложено после достижения лимита запроса.';
                $continuations[$alias]=$skip;
                continue;
            }
            [$table,$next,$reason]=$this->pages($alias,$fields,$filters,$skip,$max-$count,$until,$guard);
            if ($reason!==null) { $warnings[]=$title.' — '.$reason; }
            if ($table===null) { $failures[]='document_read_failed'; $unavailable=true; continue; }
            if ($next!==null) { $continuations[$alias]=$next; }
            $count+=$table['row_count'];
            $table['date_field']=$dateField;
            $guard();
            $reportTables[]=$this->decorate($table,$request,$scope);
        }
        $request['next_offsets']=$continuations;
        if ($reportTables===[]) {
            return $reply($warnings!==[]?implode("\n",$warnings):'Не удалось прочитать список документов.',$request,'none')
                +['plan_error'=>count(array_unique($failures))===1?$failures[0]:'document_read_failed'];
        }
        $lines=[count($aliases)===1?Report::sourceName($aliases[0]):'Документы УПП',Report::periodLabel([
            'type'=>'interval','first'=>$request['period'][0],'last'=>$request['period'][1],
            'text'=>implode(' — ',$request['period']),
        ]).'.'];
        $scopeLabels=[];
        if ($dateField!=='Date') { $scopeLabels[]='Период по полю «'.Report::fieldName($dateField).'»'; }
        foreach ($scope as $name=>$match) { $scopeLabels[]=Report::sourceName($name).' — '.Report::publicText($match['name']); }
        if (isset($request['posted'])) { $scopeLabels[]=$request['posted']?'Только проведённые':'Только непроведённые'; }
        if ($scopeLabels!==[]) { $lines[]='Отбор: '.implode(', ',$scopeLabels).'.'; }
        else { $lines[]='Отбор: без дополнительных отборов.'; }
        if (isset(self::GROUPS[$request['detail']])) { $lines[]='Разрез: '.Report::fieldName(self::GROUPS[$request['detail']]).'.'; }
        $complete=$offsets===[] && $continuations===[] && !$unavailable && !in_array(true,array_column($reportTables,'partial'),true);
        $lines[]=$count===0 && $complete ? 'По указанному отбору 1С не вернула документов.'
            : ($complete?'Документов: ':'Прочитано документов: ').$count.'.';
        $summaryRows=[];
        foreach ($reportTables as $table) {
            if ($complete && ($request['metric']??null)==='document_count') {
                $groups=$table['group_counts']?:['Все документы'=>$table['row_count']];
                foreach ($groups as $group=>$number) {
                    $summaryRows[]=['ВидДокумента'=>Report::sourceName($table['source']),'Разрез'=>$group,'КоличествоДокументов'=>$number];
                }
            }
            foreach (array_slice($table['group_counts'],0,12,true) as $group=>$number) {
                if (!$complete && ($request['metric'] ?? null)==='document_count') { break; }
                $lines[]=Report::publicText($group).' — '.$number.($complete?'':' в выборке').'.';
            }
            if (count($table['group_counts'])>12) { $lines[]='В чате показано до 12 групп. Остальные строки можно просмотреть в Excel.'; }
            if (($request['metric'] ?? null)==='document_amount') {
                $summary=$complete?$this->amounts($table):null;
                if ($summary===null) {
                    $lines[]='Сумма документов не рассчитана: не подтверждены полнота, сумма или валюта отдельных строк.';
                } else {
                    foreach ($summary as $currency=>$amount) {
                        $lines[]='Сумма документов, '.$currency.' — '.Report::number($amount,2).'.';
                        $summaryRows[]=['ВидДокумента'=>Report::sourceName($table['source']),'Валюта'=>$currency,'СуммаДокументов'=>$amount];
                    }
                    $lines[]='Суммы заголовков документов не показывают оборот или факт оплаты.';
                }
            }
            if (($request['metric'] ?? null)!=='document_count') {
                foreach (array_slice($table['rows'],0,4) as $row) {
                    $cells=[Report::sourceName($table['source']),Report::publicText((string)$row['Number']),
                        substr((string)$row['Date'],0,10),($row['Posted'] ?? false)?'проведён':'не проведён'];
                    foreach (['Организация_Key_Название','Контрагент_Key_Название','ДоговорКонтрагента_Key_Название'] as $field) {
                        if (!empty($row[$field])) { $cells[]=Report::publicText($row[$field]); }
                    }
                    if (($request['metric']??null)==='document_amount') {
                        $amount=Report::number($row['СуммаДокумента']??null,2);
                        $currency=$row['ВалютаДокумента_Key_Название']??null;
                        $cells[]='Сумма: '.$amount;
                        $cells[]='Валюта: '.(is_string($currency) && $currency!==''?Report::publicText($currency):'не подтверждена');
                    }
                    if ($dateField!=='Date' || ($request['show_order_dates'] ?? false)) {
                        foreach (OData::orderDateFields($table['source']) as $field) {
                            $cells[]=Report::fieldName($field).' — '.($row[$field] ?? 'не указана');
                        }
                    }
                    $lines[]='• '.implode(' · ',$cells);
                }
            }
        }
        if ($continuations!==[]) { $warnings[]='Чтобы продолжить с сохранёнными отборами, напишите «Следующая страница».'; }
        if (!$complete && $count===0) { $warnings[]='По неполной проверке нельзя установить, что документы отсутствуют.'; }
        if ($count>4 && !$request['excel']) { $lines[]='Для полного списка прочитанных документов запросите Excel.'; }
        if ($warnings!==[]) { array_push($lines,...array_unique($warnings)); }
        if (($request['all_documents'] ?? false) && !$complete) {
            $lines[]='Полный XLSX не сформирован: 1С не вернула весь набор в пределах безопасного чтения.';
        }
        if ($request['excel'] && $summaryRows!==[]) {
            $numberField=$request['metric']==='document_count'?'КоличествоДокументов':'СуммаДокументов';
            $reportTables[]=['source'=>'document_summary','rows'=>$summaryRows,'row_count'=>count($summaryRows),
                'number_fields'=>[$numberField],'partial'=>false,
                'period'=>['start'=>$request['period'][0],'end_inclusive'=>$request['period'][1]]];
        }
        $attachment=$request['excel'] && (!($request['all_documents'] ?? false) || $complete) ? ['kind'=>'report','title'=>$lines[0],
            'organization'=>$scope['organizations']['name'] ?? 'Все организации по применённым отборам',
            'tables'=>$reportTables,'comparison'=>null,'scope_labels'=>$scopeLabels,
            'group_label'=>isset(self::GROUPS[$request['detail']])?Report::fieldName(self::GROUPS[$request['detail']]):null,
            'warnings'=>$warnings] : null;
        return ['text'=>mb_substr(implode("\n",$lines),0,9500),'attachment'=>$attachment,'report_state'=>$request];
    }

    private function tradeRows(array $request,array $scope,array $target,callable $guard): array
    {
        $reply=static fn(string $text,string $kind='clarification',?array $attachment=null): array=>
            ['text'=>$text,'attachment'=>$attachment,'report_state'=>$request,'context_kind'=>$kind];
        $source=$target['source'];
        if (!in_array($source,['purchase_receipt','sales_shipment'],true)) {
            return $reply('Детализация этого вида документа недоступна.');
        }
        $purchase=$source==='purchase_receipt';
        $genitive=$purchase?'поступления':'реализации';
        $title=$purchase?'Строки поступления товаров и услуг':'Строки реализации товаров и услуг';
        if (empty($scope['organizations']) || $target['number']===null || ($request['posted']??true)===false
            || array_diff(array_keys($scope),['organizations','counterparties','contracts','products'])!==[]
            || ($request['page_requested']??false) || ($request['detail']!==null
                && ($request['detail']!=='products' || !isset($scope['products']))) || $request['metric']!==null || $request['limit']!==null) {
            return $reply('Укажите одну организацию, номер и дату проведённого документа '.$genitive.'. '
                .'Можно уточнить контрагента, договор и номенклатуру.');
        }
        [$start,$end]=$request['period'];
        $filters=[['field'=>'Date','op'=>'ge','value'=>$start.'T00:00:00'],['field'=>'Date','op'=>'le','value'=>$end.'T23:59:59'],
            ['field'=>'DeletionMark','op'=>'eq','value'=>false],['field'=>'Posted','op'=>'eq','value'=>true],
            ['field'=>'Number','op'=>'eq','value'=>$target['number']]];
        $expected=['Number'=>$target['number']];
        foreach (array_diff_key($scope,['products'=>true]) as $alias=>$match) {
            $field=self::FILTERS[$alias];
            $expected[$field]=$match['ref_key'];
            $filters[]=['field'=>$field,'op'=>'eq','value'=>$match['ref_key']];
        }
        $fields=['Ref_Key','Date','Posted','DeletionMark','ВалютаДокумента_Key','Контрагент_Key','ДоговорКонтрагента_Key',
            'СуммаВключаетНДС','УчитыватьНДС','Организация_Key','Number'];
        $this->odata->requireReportScope($expected);
        $product=$scope['products']['ref_key']??null;
        try {
            $guard();
            $result=$this->odata->read($source,$fields,$filters,min(2,$this->odata->rowLimit()));
            if ($result['partial'] || $result['row_count']>1) {
                return $reply('Найдено несколько '.($purchase?'поступлений':'реализаций').' с таким номером. Уточните дату.');
            }
            if ($result['rows']===[]) { return $reply('Проведённый документ '.$genitive.' с такими отборами не найден.'); }
            $header=$result['rows'][0];
            $date=substr((string)$header['Date'],0,10);
            if (!Report::isGuid($header['Ref_Key']) || $date<$start || $date>$end || $header['Posted']!==true
                || $header['DeletionMark']!==false || !is_bool($header['СуммаВключаетНДС']) || !is_bool($header['УчитыватьНДС'])) {
                throw new UpstreamError('scope_mismatch','1С');
            }
            $currencyKey=$header['ВалютаДокумента_Key'];
            if (!Report::isGuid($currencyKey)) { throw new UpstreamError('response','1С'); }
            $guard();
            $currency=$this->odata->resolveRefs('currencies',[$currencyKey])[strtolower($currencyKey)]??null;
            if (!is_string($currency)) { return $reply('1С не подтвердила валюту документа. Цены и суммы не показаны.','none'); }
            $sections=[];
            foreach ($target['parts'] as $part) { $sections[$part]=$this->odata->tradeDocumentRows($source,$header['Ref_Key'],$part,$product,$guard); }
        } catch (UpstreamError | \InvalidArgumentException $error) { return $reply($error->getMessage(),'none'); }

        $organization=Report::publicText($scope['organizations']['name']);
        $scopeLabels=['Организация — '.$organization,($purchase?'Поступление':'Реализация').' № '.Report::publicText($header['Number']).' от '.$date,
            'Валюта документа — '.Report::publicText($currency)];
        foreach (array_diff_key($scope,['organizations'=>true]) as $alias=>$match) {
            $scopeLabels[]=Report::sourceName($alias).' — '.Report::publicText($match['name']);
        }
        $taxMode=!$header['УчитыватьНДС']?'НДС в документе не учитывается.':($header['СуммаВключаетНДС']?
            'Сумма строки включает НДС.':'Сумма строки указана без НДС.');
        $warning=$taxMode.' Количество и цена приведены в единицах строки и валюте документа. '
            .($purchase?'Дополнительные расходы, возвраты и оплаты учитываются отдельно.':'Корректировки, возвраты и оплаты учитываются отдельно.');
        $text=[$title,...$scopeLabels,$warning];
        $tables=[];
        foreach ($sections as $part=>$entries) {
            $text[]=($part==='goods'?'Товары':'Услуги').' · строк '.count($entries).'.';
            $names=$this->documentLineLabels('products',$entries,['Номенклатура_Key'],$guard);
            $units=$this->documentLineLabels('storage_units',$entries,['ЕдиницаИзмерения_Key'],$guard);
            $rows=[];
            foreach ($entries as $entry) {
                $name=$names[strtolower((string)$entry['Номенклатура_Key'])]??'Наименование не подтверждено';
                $unit=$part==='goods'?($units[strtolower((string)$entry['ЕдиницаИзмерения_Key'])]??'Единица не подтверждена'):null;
                $rows[]=['НомерСтроки'=>(string)$entry['LineNumber'],'Номенклатура'=>Report::publicText($name),
                    'ЕдиницаИзмерения'=>$unit,'Количество'=>$entry['Количество'],'Цена'=>$entry['Цена'],'Сумма'=>$entry['Сумма'],
                    'СтавкаНДС'=>Report::publicText((string)$entry['СтавкаНДС']),'СуммаНДС'=>$entry['СуммаНДС']];
                if (count($rows)<=3) {
                    $text[]='• '.Report::publicText($name).' — '.Report::number($entry['Количество']).($unit===null?'':' '.Report::publicText($unit))
                        .', цена '.Report::number($entry['Цена'],2).', сумма '.Report::number($entry['Сумма'],2)
                        .', НДС '.Report::number($entry['СуммаНДС'],2).'.';
                }
            }
            if (count($entries)>3) { $text[]='Полный раздел доступен в Excel.'; }
            if ($rows!==[]) {
                $tables[]=['source'=>($purchase?'purchase_':'sales_').$part.'_rows','rows'=>$rows,'number_fields'=>['Количество','Цена','Сумма','СуммаНДС'],
                    'period'=>['start'=>$date,'end_inclusive'=>$date],'currency'=>Report::publicText($currency),'partial'=>false];
            }
        }
        return $reply(implode("\n",$text),'report',$request['excel'] && $tables!==[]?[
            'kind'=>'report','title'=>$title,'organization'=>$organization,'scope_labels'=>$scopeLabels,
            'tables'=>$tables,'comparison'=>null,'warnings'=>[$warning],
        ]:null);
    }

    private function shiftRows(array $request,array $scope,callable $guard): array
    {
        $reply=static fn(string $text,string $kind='clarification',?array $attachment=null): array=>
            ['text'=>$text,'attachment'=>$attachment,'report_state'=>$request,'context_kind'=>$kind];
        if (array_keys($scope)!==['organizations'] || ($request['posted']??true)===false || ($request['page_requested']??false)
            || $request['detail']!==null || $request['metric']!==null || $request['limit']!==null) {
            return $reply('Укажите организацию, номер и дату проведённого сменного отчёта. Можно запросить строки продукции, материалов или оба раздела.');
        }
        $target=$request['shift_rows'];
        if ($target['number']===null) { return $reply('Укажите один точный номер сменного отчёта.'); }
        $org=$scope['organizations'];
        [$start,$end]=$request['period'];
        $fields=['Ref_Key','Number','Date','Организация_Key','Posted','DeletionMark'];
        $filters=[['field'=>'Date','op'=>'ge','value'=>$start.'T00:00:00'],['field'=>'Date','op'=>'le','value'=>$end.'T23:59:59'],
            ['field'=>'DeletionMark','op'=>'eq','value'=>false],['field'=>'Posted','op'=>'eq','value'=>true],
            ['field'=>'Организация_Key','op'=>'eq','value'=>$org['ref_key']],['field'=>'Number','op'=>'eq','value'=>$target['number']]];
        $this->odata->requireReportScope(['Организация_Key'=>$org['ref_key'],'Number'=>$target['number']]);
        try {
            $guard();
            $found=$this->odata->read('shift_production',$fields,$filters,min(2,$this->odata->rowLimit()));
            if ($found['partial'] || $found['row_count']>1) { return $reply('Найдено несколько сменных отчётов с таким номером. Уточните дату.'); }
            if ($found['rows']===[]) { return $reply('Проведённый сменный отчёт с таким номером в указанной организации и периоде не найден.'); }
            $header=$found['rows'][0];
            $day=substr((string)$header['Date'],0,10);
            if (!Report::isGuid($header['Ref_Key']) || $header['Posted']!==true || $header['DeletionMark']!==false || $day<$start || $day>$end) {
                throw new UpstreamError('scope_mismatch','1С');
            }
            $sections=[];
            foreach ($target['parts'] as $part) { $sections[$part]=$this->odata->shiftDocumentRows($header['Ref_Key'],$part,$guard); }
        } catch (UpstreamError|\InvalidArgumentException $error) { return $reply($error->getMessage(),'none'); }

        $organization=Report::publicText($org['name']);
        $title='Строки отчёта производства за смену';
        $scopeLabels=['Организация — '.$organization,'Отчёт № '.Report::publicText($header['Number']).' от '.$day];
        $warning='Показаны данные проведённого документа. Количество приведено в единицах строки. Сверка выпуска и расхода по регистрам выполняется отдельно.';
        $text=[$title,...$scopeLabels,$warning];
        $tables=[];
        foreach ($sections as $part=>$entries) {
            $text[]=($part==='products'?'Продукция':'Материалы').' · строк '.count($entries).'.';
            if ($entries===[]) { continue; }
            $names=$this->documentLineLabels('products',$entries,['Номенклатура_Key','Продукция_Key'],$guard);
            $units=$this->documentLineLabels('storage_units',$entries,['ЕдиницаИзмерения_Key'],$guard);
            $rows=[];
            foreach ($entries as $entry) {
                $key=(string)($entry['Продукция_Key']??'');
                if (!Report::isGuid($key) || $key==='00000000-0000-0000-0000-000000000000') { $key=(string)($entry['Номенклатура_Key']??''); }
                $product=$names[strtolower($key)]??'Название не подтверждено';
                $unit=$units[$entry['ЕдиницаИзмерения_Key']??'']??'Единица не подтверждена';
                $rows[]=['НомерСтроки'=>(string)$entry['LineNumber'],'Номенклатура'=>Report::publicText($product),
                    'ЕдиницаИзмерения'=>Report::publicText($unit),'Количество'=>$entry['Количество'],'Коэффициент'=>$entry['Коэффициент']];
                if (count($rows)<=4) {
                    $text[]='• '.Report::publicText($product).' — '.Report::number((string)$entry['Количество'],3).' '.Report::publicText($unit);
                }
            }
            if (count($entries)>4) { $text[]='Полный раздел доступен в Excel.'; }
            $tables[]=['source'=>'shift_'.$part.'_rows','rows'=>$rows,'number_fields'=>['Количество','Коэффициент'],
                'period'=>['start'=>$start,'end_inclusive'=>$end],'partial'=>false];
        }
        return $reply(implode("\n",$text),'report',$request['excel'] && $tables!==[]?[
            'kind'=>'report','title'=>$title,'organization'=>$organization,'scope_labels'=>$scopeLabels,
            'tables'=>$tables,'comparison'=>null,'warnings'=>[$warning],
        ]:null);
    }

    private function documentLineLabels(string $alias,array $rows,array $fields,callable $guard): array
    {
        $refs=[];
        foreach ($rows as $row) {
            foreach ($fields as $field) {
                $key=$row[$field]??null;
                if (Report::isGuid($key) && $key!=='00000000-0000-0000-0000-000000000000') { $refs[$key]=true; }
            }
        }
        $names=[];
        foreach (array_slice(array_chunk(array_keys($refs),min(12,$this->odata->rowLimit())),0,3) as $batch) {
            $guard();
            try { $names+=$this->odata->resolveRefs($alias,$batch); }
            catch (\Exception) { break; }
        }
        return $names;
    }

    private function linkedClosure(array $request,array $scope,callable $guard): array
    {
        $reply=static fn(string $text,string $kind='clarification',?array $attachment=null): array=>
            ['text'=>$text,'attachment'=>$attachment,'report_state'=>$request,'context_kind'=>$kind];
        if (array_keys($scope)!==['organizations'] || ($request['posted'] ?? true)===false
            || ($request['page_requested'] ?? false) || isset($request['order_date_basis']) || $request['detail']!==null) {
            return $reply('Для поиска документов закрытия укажите одну организацию и период по дате заказа. Доступны проведённые документы закрытия.');
        }
        $link=$request['order_closure_link'];
        if ($link['number']===null) { return $reply('Укажите один точный номер заказа.'); }
        if (($request['metric'] ?? null)==='document_amount') {
            return $reply('Для этого запроса доступны реквизиты связанных документов закрытия. Сумма исполнения по ним не рассчитывается.');
        }
        $alias=match ($link['source']) {
            'customer_order_closure'=>'customer_order_documents',
            'supplier_order_closure'=>'supplier_order_documents',
        };
        $organization=$scope['organizations'];
        $fields=['Ref_Key','Number','Date','Организация_Key','DeletionMark'];
        $filters=[['field'=>'Date','op'=>'ge','value'=>$request['period'][0].'T00:00:00'],
            ['field'=>'Date','op'=>'le','value'=>$request['period'][1].'T23:59:59'],
            ['field'=>'DeletionMark','op'=>'eq','value'=>false],
            ['field'=>'Организация_Key','op'=>'eq','value'=>$organization['ref_key']],
            ['field'=>'Number','op'=>'eq','value'=>$link['number']]];
        $this->odata->requireReportScope(['Организация_Key'=>$organization['ref_key'],'Number'=>$link['number']]);
        try {
            $guard();
            $selected=$this->odata->read($alias,$fields,$filters,min(2,$this->odata->rowLimit()));
            if ($selected['partial'] || $selected['row_count']>1) {
                return $reply('Найдено несколько заказов с этим номером. Уточните дату заказа.');
            }
            if ($selected['rows']===[]) { return $reply('В указанной организации и периоде заказ с этим номером не найден.'); }
            $order=$selected['rows'][0];
            if ($order['DeletionMark']!==false) { throw new UpstreamError('scope_mismatch','1С'); }
            $guard();
            $this->odata->requireReportScope(['Организация_Key'=>$organization['ref_key']]);
            $headers=$this->odata->linkedOrderClosures($link['source'],$order);
        } catch (UpstreamError|\InvalidArgumentException $error) {
            return $reply($error->getMessage(),'none');
        }
        $guard();
        $title='Документы закрытия заказа';
        $number=Report::publicText((string)$order['Number']);
        $orderDate=substr((string)$order['Date'],0,10);
        $organizationName=Report::publicText($organization['name']);
        $scopeLabels=['Организация — '.$organizationName,'Заказ '.$number.' от '.$orderDate,
            'Период отбора по дате заказа'];
        $lines=[$title,...$scopeLabels];
        $rows=[];
        foreach ($headers as $header) {
            $closureNumber=Report::publicText($header['Number']);
            $closureDate=substr($header['Date'],0,10);
            $rows[]=['НомерЗаказа'=>$number,'ДатаЗаказа'=>$orderDate,'Number'=>$closureNumber,'Date'=>$closureDate];
            if (($request['metric'] ?? null)!=='document_count' && count($rows)<=4) { $lines[]='• '.$closureNumber.' от '.$closureDate; }
        }
        if ($rows===[]) { $lines[]='Проведённые документы закрытия по этому заказу не найдены.'; }
        elseif (($request['metric'] ?? null)==='document_count') { $lines[]='Документов закрытия — '.count($rows).'.'; }
        elseif (count($rows)>4) { $lines[]='Показаны первые четыре документа. Полный список можно выгрузить в Excel.'; }
        $note='Показаны связи с проведёнными документами закрытия. Степень исполнения и оплата проверяются отдельно.';
        $lines[]=$note;
        $attachment=$request['excel'] && $rows!==[]?[
            'kind'=>'report','title'=>$title,'organization'=>$organizationName,'scope_labels'=>$scopeLabels,
            'tables'=>[['source'=>$link['source'],'rows'=>$rows,'number_fields'=>[],'partial'=>false,
                'period'=>['start'=>$request['period'][0],'end_inclusive'=>$request['period'][1]]]],
            'comparison'=>null,'warnings'=>[$note],
        ]:null;
        return $reply(implode("\n",$lines),'report',$attachment);
    }

    private function pages(string $source,array $fields,array $filters,int $offset,int $max,int $until,callable $guard): array
    {
        $rows=[]; $seen=[]; $more=true; $reason=null;
        while ($more && count($rows)<$max && $offset+count($rows)<=self::MAX_OFFSET && hrtime(true)<$until) {
            $guard();
            $skip=$offset+count($rows);
            $limit=min(self::PAGE,$max-count($rows),$this->odata->rowLimit());
            try { $page=$this->odata->read($source,$fields,$filters,$limit,$skip); }
            catch (UpstreamError|\InvalidArgumentException $error) {
                if ($error instanceof UpstreamError && $error->reason==='scope_mismatch') {
                    return [null,null,$error->getMessage()];
                }
                if ($rows===[]) { return [null,null,$error->getMessage()]; }
                $reason=$error->getMessage().' Прочитана только часть страниц.';
                break;
            }
            $pageRows=$page['rows'];
            foreach ($pageRows as $record) {
                $ref=$record['Ref_Key'] ?? null;
                if (!Report::isGuid($ref) || isset($seen[strtolower($ref)])) {
                    $reason='УПП повторила строку или вернула запись без устойчивого ключа. Полнота списка не подтверждена.';
                    break 2;
                }
                $seen[strtolower($ref)]=true;
            }
            $more=$page['has_more'];
            if ($pageRows===[] && $more) {
                $reason='УПП сообщила о продолжении, но не вернула строк следующей страницы.';
                break;
            }
            array_push($rows,...$pageRows);
        }
        if ($more && $reason===null) {
            $reason=$offset+count($rows)>self::MAX_OFFSET
                ? 'Достигнут предел смещения OData. Полнота списка не подтверждена.'
                : 'Достигнут лимит строк или времени одного запроса. Показаны прочитанные страницы.';
        }
        return [['source'=>$source,'filters'=>$filters,'skip'=>$offset,'rows'=>$rows,'row_count'=>count($rows),
            'number_fields'=>$this->odata->numericFields($source),'partial'=>$more],
            $more && $offset+count($rows)<=self::MAX_OFFSET ? $offset+count($rows) : null,$reason];
    }

    private function decorate(array $table,array $request,array $scope): array
    {
        $table=$this->odata->addReferenceLabels($table,true,$request['excel']??false);
        $groupField=self::GROUPS[$request['detail']] ?? null;
        $counts=[];
        foreach ($table['rows'] as &$row) {
            unset($row['DeletionMark'],$row['ВидОперации']);
            foreach (OData::orderDateFields($table['source']) as $field) {
                if (!array_key_exists($field,$row)) { continue; }
                $date=substr((string)$row[$field],0,10);
                $row[$field]=preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date) && $date>='1900-01-01' ? $date : null;
            }
            $row['ВидДокумента']=Report::sourceName($table['source']);
            foreach ($scope as $name=>$match) {
                $field=self::FILTERS[$name];
                if (($row[$field] ?? null)===$match['ref_key']) { $row[$field.'_Название']=$match['name']; }
            }
            if ($groupField===null) { continue; }
            $key=(string)($row[$groupField] ?? '');
            $label=$row[$groupField.'_Название'] ?? ($key==='' || $key==='00000000-0000-0000-0000-000000000000'
                ? 'Значение не задано' : 'Наименование не сопоставлено');
            $row[$groupField.'_Название']=$label;
            $counts[$key]=['label'=>$label,'count'=>($counts[$key]['count'] ?? 0)+1];
        }
        unset($row);
        if ($groupField!==null) {
            usort($table['rows'],static fn($a,$b)=>[$a[$groupField.'_Название'],$a[$groupField] ?? '',$a['Date'],$a['Ref_Key']]
                <=> [$b[$groupField.'_Название'],$b[$groupField] ?? '',$b['Date'],$b['Ref_Key']]);
        }
        $table['group_counts']=[];
        foreach ($counts as $group) {
            $name=$group['label'];
            $table['group_counts'][$name]=($table['group_counts'][$name] ?? 0)+$group['count'];
        }
        return $table;
    }

    private function amounts(array $table): ?array
    {
        $amounts=[];
        $names=[];
        foreach ($table['rows'] as $row) {
            $amount=$row['СуммаДокумента'] ?? null;
            $currency=$row['ВалютаДокумента_Key'] ?? null;
            $label=$row['ВалютаДокумента_Key_Название'] ?? null;
            if (!is_scalar($amount) || !preg_match('/^-?[0-9]+(?:\.[0-9]{1,6})?$/D',(string)$amount) ||
                !Report::isGuid($currency) || !is_string($label)) { return null; }
            if (isset($names[$label]) && $names[$label]!==$currency) { return null; }
            $names[$label]=$currency;
            $amounts[$label]=bcadd($amounts[$label] ?? '0',(string)$amount,6);
        }
        return $table['rows']!==[]?$amounts:null;
    }
}

<?php
declare(strict_types=1);
namespace Sib\Management;

/** Executes a PHP report plan. The provider cannot choose a substitute source. */
final class ManagedReport
{
    private const FILTERS = OData::NAMED_SCOPE_FIELDS + ['product_kinds'=>'ВидНоменклатуры_Key'];

    public function __construct(private OData $odata,private Tools $tools) {}

    public function productionReceipts(array $request,callable $guard): array
    {
        $reply=static fn(string $text,string $kind='clarification',?array $attachment=null): array=>
            ['text'=>$text,'attachment'=>$attachment,'report_state'=>$request,'context_kind'=>$kind];
        $scopes=$request['scopes'];
        if (!isset($scopes['organizations'],$scopes['products']) || count($scopes)!==2
            || !is_string($request['production_order_number']??null) || $request['period']===null
            || ($request['compare_requested']??false) || $request['previous']!==null || $request['as_of']
            || $request['limit']!==null || isset($request['rank_limit']) || !in_array($request['detail'],[null,'movement'],true)) {
            return $reply('Укажите одну организацию, номенклатуру, номер производственного заказа и один период складского прихода.');
        }
        $matches=[];
        foreach (['organizations','products'] as $catalog) {
            $guard();
            $found=$this->tools->run('resolve_name',['source'=>$catalog,'name'=>$scopes[$catalog]]);
            if (($found['status']??null)!=='resolved') {
                return $reply($this->tools->clarification()??$found['error']??'Не удалось подтвердить точный отбор.');
            }
            $matches[$catalog]=$found['match'];
        }
        $org=$matches['organizations'];
        $item=$matches['products'];
        try {
            $guard();
            $this->odata->requireReportScope(['Организация_Key'=>$org['ref_key']]);
            $order=$this->odata->findProductionOrder($request['production_order_number'],$org['ref_key'],$request['production_order_date']??null);
            if ($order===null) { return $reply('Проведённый производственный заказ с указанным номером не найден.'); }
            $result=$this->odata->readOrderReceiptComparison($order['ref_key'],$org['ref_key'],$item['ref_key'],$request['period'],$guard);
            $guard();
            $unit=$this->odata->resolveRefs('storage_units',[$result['unit']])[$result['unit']]??null;
            if ($unit===null) { return $reply('Не удалось подтвердить наименование единицы хранения.'); }
        } catch (UpstreamError|\InvalidArgumentException $error) { return $reply($error->getMessage(),'none'); }
        $title='План заказа и приход на склад';
        $organization=Report::publicText($org['name']);
        $itemName=Report::publicText($item['name']);
        $unit=Report::publicText($unit);
        $scopeLabels=['Организация — '.$organization,'Заказ — '.Report::publicText($order['name']),'Номенклатура — '.$itemName];
        $warning='План относится ко всему заказу, а приход — к указанному периоду. Приход подтверждён по связанным проведённым сменным отчётам.';
        [$start,$end]=$request['period'];
        $period=['start'=>$start,'end_inclusive'=>$end];
        $text=[$title,...$scopeLabels,Report::period(['period'=>$period])['text'],$warning];
        $text[]='План заказа — '.($result['plan']===null?'1С не вернула строк плана':Report::number($result['plan']).' '.$unit).'.';
        $text[]='Приход на склад — '.($result['receipt']===null?'подтверждённых строк за период нет':Report::number($result['receipt']).' '.$unit).'.';
        $tables=[['source'=>'production_receipt_comparison','rows'=>[['Номенклатура'=>$itemName,'ЕдиницаИзмерения'=>$unit,
            'КоличествоПлан'=>$result['plan'],'КоличествоReceipt'=>$result['receipt']]],'number_fields'=>['КоличествоПлан','КоличествоReceipt'],
            'period'=>$period,'partial'=>false]];
        if ($result['documents']!==[]) {
            $tables[]=['source'=>'production_receipt_documents','rows'=>$result['documents'],'number_fields'=>['КоличествоReceipt'],
                'period'=>$period,'partial'=>false];
        }
        return $reply(implode("\n",$text),'report',$request['excel']?['kind'=>'report','title'=>$title,'organization'=>$organization,
            'scope_labels'=>$scopeLabels,'tables'=>$tables,'comparison'=>null,'warnings'=>[$warning]]:null);
    }

    public static function source(array $request): string
    {
        return match ($request['domain']) {
            'sales'=>match ($request['detail']) {
                'parties'=>'sales_by_customer','projects'=>'sales_by_project',
                'products'=>'sales_by_product','departments'=>'sales_by_department',
                default=>isset($request['scopes']['projects']) && count(array_diff_key($request['scopes'],['organizations'=>true,'projects'=>true]))===0
                    && !in_array($request['metric'],['quantity','undiscounted'],true)?'sales_by_project':'sales_by_org',
            },
            'purchases'=>match (true) {
                isset($request['scopes']['projects']) && ($request['detail']==='products'
                    || isset($request['scopes']['product_kinds']) || isset($request['project_purchase_view']))=>'purchases_by_project_product',
                $request['detail']==='projects' || isset($request['scopes']['projects'])=>'purchases_by_project',
                in_array($request['detail'],[null,'organizations'],true) && isset($request['scopes']['organizations']) && count($request['scopes'])===1
                    && !isset($request['rank_limit'])=>'purchases_by_org',
                default=>'purchases_by_supplier',
            },
            'cash'=>$request['detail']==='cash_accounts'?'cash_accounts':'cash_balance',
            'cash_flow'=>(isset($request['scopes']['projects']) && (($request['cash_direction']??null)==='outgoing' ||
                (!isset($request['cash_direction']) && ($request['project_payments']??false))))?'payments_by_project':
                ($request['detail']==='projects' || isset($request['scopes']['projects'])?'cash_flow_by_project':'cash_flow'),
            'stock'=>($request['metric']==='turnover' || $request['detail']==='movement')?'warehouse_movement':'warehouse_balance',
            'free_stock'=>'free_stock',
            'stock_discrepancy'=>'stock_diff_free',
            'stock_reserve'=>'warehouse_reserve',
            'customer_orders','supplier_orders','production_orders'=>match ([$request['domain'],$request['detail']]) {
                ['customer_orders','balance']=>'customer_order_balance',
                ['customer_orders','movement']=>'customer_order_period',
                ['supplier_orders','balance']=>'supplier_order_balance',
                ['supplier_orders','movement']=>'supplier_order_period',
                ['production_orders','balance']=>'production_order_balance',
                ['production_orders','movement']=>'production_order_period',
                ['customer_orders','parties'],['customer_orders','contracts']=>'customer_order_balance',
                ['supplier_orders','parties'],['supplier_orders','contracts']=>'supplier_order_balance',
                ['production_orders','contracts'],['production_orders','organizations']=>'production_order_balance',
                default=>match ($request['domain']) {
                    'customer_orders'=>'customer_order_documents','supplier_orders'=>'supplier_order_documents',default=>'production_orders',
                },
            },
            'settlements'=>match (true) {
                $request['detail']==='documents'=>'settlement_movements',
                $request['detail']==='settlement_documents'=>'settlement_documents',
                $request['as_of']=>'settlements_by_contract',
                $request['detail']==='contracts'=>'settlements_period',
                $request['detail']==='parties'=>'settlements_counterparty_period',
                default=>'settlements_organization_period',
            },
        };
    }

    public function answer(array $request): array
    {
        $reply = static fn(string $text,array $state,string $kind='clarification'): array=>
            ['text'=>$text,'attachment'=>null,'report_state'=>$state,'context_kind'=>$kind];
        $source = self::source($request);
        $projectPayments=$source==='payments_by_project';
        if ($request['metric']==='net_cash' && $source!=='cash_flow') {
            return $reply('Чистый поток в запрошенном разрезе не имеет сверенной методики. Укажите организацию без проектного разреза.',$request);
        }
        $cashDirection=$source==='cash_flow' && in_array($request['cash_direction']??null,['incoming','outgoing'],true);
        if ($cashDirection && ($request['as_of'] || $request['previous']!==null || ($request['compare_requested']??false)
            || $request['limit']!==null || !in_array($request['metric'],[null,'turnover'],true))) {
            return $reply('Для расшифровки одного направления денег укажите один период и полный перечень статей ДДС.',$request);
        }
        $projectProducts=$source==='purchases_by_project_product';
        $purchaseView=$request['project_purchase_view']??null;
        if ($projectProducts && ($request['as_of'] || $request['previous']!==null || ($request['compare_requested']??false)
            || $request['limit']!==null || !in_array($request['metric'],[null,'quantity','turnover'],true))) {
            return $reply('Для закупок по номенклатуре одного проекта укажите один период и полный перечень позиций.',$request);
        }
        if ($projectPayments && $request['detail']==='cash_articles') {
            return $reply('Для платежей по проекту доступен итог по проекту, но не подтверждён разрез по статьям ДДС. '
                .'Отбор по проекту не снят. Можно запросить общий итог по проекту или статьи ДДС без отбора по проекту.',$request);
        }
        if ($projectPayments && (!isset($request['scopes']['projects']) || !in_array($request['detail'],[null,'organizations'],true) || $request['as_of']
            || $request['previous']!==null || ($request['compare_requested']??false) || $request['metric']!==null)) {
            return $reply('Для исходящих движений укажите один проект и один период без дополнительных разрезов.',$request);
        }
        $productionPeriod=$source==='production_order_period';
        $numberRequested=array_key_exists('production_order_number',$request);
        if ($numberRequested && !$productionPeriod) {
            return $reply('Для отбора по номеру запросите движения производственного заказа за период.',$request);
        }
        if ($productionPeriod) {
            if ($numberRequested && !is_string($request['production_order_number'])) {
                return $reply('Укажите один точный номер производственного заказа после знака №.',$request);
            }
            if ($request['as_of'] || $request['previous']!==null || ($request['compare_requested']??false)) {
                return $reply('Для движений производственных заказов укажите один период. Сравнение количеств пока недоступно.',$request);
            }
            if (!isset($request['scopes']['departments'])) {
                return $reply('Укажите подразделение регистра производственных заказов.',$request);
            }
            if ($numberRequested!==isset($request['scopes']['organizations'])) {
                return $reply('Для отбора по организации укажите также номер производственного заказа и наоборот.',$request);
            }
        }
        $virtual = $this->odata->describeVirtual();
        $ordinary = $this->odata->describe();
        $definition = $virtual[$source] ?? $ordinary[$source] ?? null;
        if (isset($request['rank_limit'])) {
            if (!($request['rank_supported'] ?? false) || !isset(Tools::RANK_SOURCES[$source])
                || $request['detail']!==($source==='sales_by_product'?'products':'parties')
                || !in_array($request['metric'],[null,'turnover'],true)
                || $request['previous']!==null || ($request['compare_requested'] ?? false)) {
                return $reply(Tools::RANK_HELP,$request);
            }
            if ($request['rank_limit']<1 || $request['rank_limit']>20) {
                return $reply('Для рейтинга укажите от 1 до 20 участников.',$request);
            }
            if (!isset($request['scopes']['organizations']) || isset($request['scopes'][Tools::RANK_SOURCES[$source][0]])) {
                return $reply('Для рейтинга укажите одну организацию и период. Уберите отбор по участнику рейтинга, чтобы сравнить несколько участников.',$request);
            }
        }
        if (isset($request['order_date_basis']) && isset($virtual[$source])) {
            return $reply('Срок доступен в документах заказа. Для остатка или движения регистра этот отбор недоступен.',$request);
        }
        if ($request['metric']==='debt') {
            if (($request['debt_side'] ?? 'debt_unspecified')==='debt_unspecified') {
                return $reply('Уточните направление: контрагент должен нашим организациям или наши организации должны контрагенту? '
                    .'Дата и разрез сохранены.',$request);
            }
            $label=match ($request['debt_side']) {
                'receivable'=>'дебиторская задолженность','payable'=>'кредиторская задолженность',
                'advances_received'=>'полученные авансы','advances_paid'=>'выданные авансы',
                default=>'дебиторская и кредиторская задолженность и авансы',
            };
            if ($definition===null) {
                return $reply('Источник задолженности отсутствует в профиле 1С.',$request);
            }
            return $reply('Запрошенный показатель: '.$label.'. Для него пока нет сверенного источника, '
                .'раздельно показывающего долг и авансы. Можно отдельным запросом получить сальдо взаиморасчётов.',$request);
        }
        if ($request['detail']==='documents' && $request['domain']!=='settlements' && isset($virtual[$source])) {
            return $reply('Источник «'.Report::sourceName($source).'» показывает данные регистра без проверенной детализации по документам. '
                .'Для запрошенной детализации пока нет подтверждённого источника.',$request);
        }
        $expectedDimension = ['organizations'=>'Организация','contracts'=>'ДоговорКонтрагента','projects'=>'Проект','parties'=>'Контрагент',
            'warehouses'=>'Склад','products'=>'Номенклатура','departments'=>'Подразделение','cash_articles'=>'СтатьяДвиженияДенежныхСредств','deals'=>'Сделка','days'=>'Период'][$request['detail']??''] ?? null;
        if ($definition===null || ($expectedDimension!==null && !in_array($expectedDimension,$definition['dimensions'] ?? [],true))) {
            return $reply('В профиле 1С нет доступного источника для запрошенного разреза «'.Report::sourceName($source).'».',$request);
        }
        $organizationRequired=($cashDirection || in_array($source,['sales_by_product','sales_by_department','cash_flow_by_project','payments_by_project',
            'purchases_by_project','purchases_by_project_product'],true)) && !isset($request['scopes']['organizations']);
        $scopeLimit=$projectPayments && $organizationRequired
            ?'Текущий источник платежей поддерживает отбор по одной организации. '
                .($request['detail']==='organizations'?'Разрез по организациям сохранён. ':''):'';
        if ($request['period']===null) {
            $request['awaiting']=['period'=>($definition['function']??null)==='Balance'?'snapshot':'interval',
                'filters'=>$organizationRequired?['organizations']:[]];
            if ($request['period_needs_bounds']??false) {
                $organization=$organizationRequired?' и организацию':'';
                return $reply($scopeLimit.'Укажите даты начала и окончания отчёта'.$organization.'. '
                    .'Показатель и отборы сохранены.',$request);
            }
            return $reply($scopeLimit.'Укажите период для отчёта «'.Report::sourceName($source).'»'
                .($organizationRequired?' и название организации.':'. Можно написать «за этот год» или указать даты.'),$request);
        }
        $maxDays=$projectPayments?731:366;
        if (($definition['function']??null)==='Turnovers') {
            foreach (array_filter([$request['period'],$request['previous']]) as [$start,$end]) {
                if ((new \DateTimeImmutable($start))->diff(new \DateTimeImmutable($end))->days >= $maxDays) {
                    return $reply('Этот источник поддерживает интервал до '.$maxDays.' дней. '
                        .'Укажите допустимый период. Остальные параметры сохранены.',$request);
                }
            }
        }
        if ($request['domain']==='stock_discrepancy') {
            if (!isset($request['scopes']['warehouses'],$request['scopes']['products'])) {
                return $reply('Укажите склад и номенклатуру для анализа расхождения свободных остатков. Период сохранён.',$request);
            }
            if (($request['as_of'] ?? false) || $request['previous']!==null || ($request['compare_requested'] ?? false)) {
                return $reply('Для анализа расхождения свободных остатков нужен один период. Укажите его начало и конец.',$request);
            }
        }
        if (($request['snapshot_now'] ?? false) && ($definition['function'] ?? null)!=='Balance') {
            return $reply('Источник для этого показателя требует период. Укажите его начало и конец.',$request);
        }
        if ($request['metric']==='net_cash' && !isset($request['scopes']['organizations'])) {
            return $reply('Укажите организацию для расчёта чистого денежного потока. Период сохранён.',$request);
        }
        if ($organizationRequired) {
            $request['awaiting']=['filters'=>['organizations']];
            return $reply($scopeLimit.(($request['wide_allowed']??false)?'Этот источник требует одну организацию; отчёт без отбора по организации недоступен. ':'').'Укажите название организации. Период сохранён.',$request);
        }
        if ($source==='cash_flow_by_project' && ($request['metric']==='net_cash' || $request['previous']!==null
            || ($request['compare_requested']??false))) {
            return $reply('По проектам доступны фактические движения с отдельными направлениями. Чистый поток и сравнение периодов по проектам пока не сверены.',$request);
        }
        if ($source==='warehouse_reserve' && !isset($request['scopes']['warehouses']) && !isset($request['scopes']['products'])) {
            return $reply('Укажите склад или товар для отчёта по резерву. Дата сохранена.',$request);
        }
        if ($source==='warehouse_reserve' &&
            (($request['period'][0]!==$request['period'][1] && !$request['as_of']) || $request['previous']!==null)) {
            return $reply('Регистр резерва показывает остаток на дату. Укажите дату среза.',$request);
        }
        if (($request['compare_requested'] ?? false) && $request['previous']===null) {
            return $reply('Текущий период сохранён. Укажите период, с которым его сравнить.',$request);
        }
        if (isset($request['scopes']['party'])) {
            $name = $request['scopes']['party'];
            try {
                $org = $this->odata->resolveName('organizations',$name);
                $counterparty = $this->odata->resolveName('counterparties',$name);
            } catch (UpstreamError $error) {
                return $reply($error->getMessage(),$request,'none');
            }
            if ($org['status']==='resolved' && $counterparty['status']==='not_found') {
                $request['scopes']['organizations'] = $org['match']['name'];
                $request['resolved']['organizations'] = ['input'=>$org['match']['name'],'match'=>$org['match']];
            } elseif ($counterparty['status']==='resolved' && $org['status']==='not_found') {
                $request['scopes']['counterparties'] = $counterparty['match']['name'];
                $request['resolved']['counterparties'] = ['input'=>$counterparty['match']['name'],'match'=>$counterparty['match']];
            } elseif ($org['status']==='not_found' && $counterparty['status']==='not_found') {
                return $reply('Сторона расчётов не найдена в организациях или контрагентах. Уточните её название.',$request);
            } else {
                return $reply('Уточните роль стороны расчётов: «по организации …» или «по контрагенту …». Период и детализация сохранены.',$request);
            }
            unset($request['scopes']['party']);
        }
        $filters = [];
        $scopeFields = self::FILTERS;
        foreach ($scopeFields as $role=>$fallback) {
            $scopeFields[$role]=OData::scopeField($role,$fallback,$definition) ?? $fallback;
        }
        $allowed = isset($virtual[$source]) ? array_keys($definition['filter_fields']) : $definition['filter_fields'];
        foreach ($request['scopes'] as $catalog=>$name) {
            $field = $scopeFields[$catalog] ?? null;
            $fromOrder=$productionPeriod && $field==='Организация_Key';
            if ($field===null || (!$fromOrder && !in_array($field,$allowed,true))) {
                return $reply('Источник «'.Report::sourceName($source).'» не поддерживает запрошенный отбор по справочнику «'.Report::sourceName($catalog).'».',$request);
            }
            if (isset($request['resolved'][$catalog]) && $request['resolved'][$catalog]['input']===$name) {
                $match = $request['resolved'][$catalog]['match'];
            } else {
                if ($catalog==='product_kinds') {
                    try { $result=$this->odata->resolveProjectProductKind($name); }
                    catch (UpstreamError | \InvalidArgumentException $error) { return $reply($error->getMessage(),$request,'none'); }
                } else {
                    $result=$this->tools->run('resolve_name',['source'=>$catalog,'name'=>$name]);
                }
                if (($result['status'] ?? '')!=='resolved') {
                    $request['awaiting']=['filters'=>[$catalog]];
                    if (($result['candidates'] ?? [])!==[]) {
                        $request['choice'] = ['catalog'=>$catalog,'names'=>array_values(array_unique(array_column($result['candidates'],'name')))];
                    }
                    return $reply($catalog==='product_kinds'?'Укажите точное действующее название вида номенклатуры из УПП.':
                        ($this->tools->clarification() ?? $result['error'] ?? 'Справочник временно недоступен. Запрошенные параметры сохранены.'),
                        $request,isset($result['error'])?'none':'clarification');
                }
                $match = $result['match'];
            }
            $this->tools->rememberName($match);
            $request['resolved'][$catalog] = ['input'=>$name,'match'=>$match];
            if (!$fromOrder) { $filters[] = ['field'=>$field,'op'=>'eq','value'=>$match['ref_key']]; }
        }
        unset($request['choice'],$request['awaiting']);
        $expected=[];
        foreach ($request['scopes'] as $catalog=>$name) {
            $match=$request['resolved'][$catalog] ?? null;
            if (($match['input'] ?? null)!==$name || !Report::isGuid($match['match']['ref_key'] ?? null)) {
                return $reply('Не подтверждён обязательный отбор. Уточните название объекта.',$request);
            }
            $expected[$scopeFields[$catalog]]=$match['match']['ref_key'];
        }
        if ($productionPeriod && $numberRequested) {
            $org=$request['resolved']['organizations']['match'];
            $this->odata->requireReportScope(['Организация_Key'=>$org['ref_key']]);
            try { $order=$this->odata->findProductionOrder($request['production_order_number'],$org['ref_key'],$request['production_order_date']??null); }
            catch (UpstreamError $error) { return $reply($error->getMessage(),$request,'none'); }
            catch (\InvalidArgumentException $error) { return $reply($error->getMessage(),$request); }
            if ($order===null) { return $reply('Проведённый производственный заказ с таким номером не найден в выбранной организации.',$request); }
            $this->tools->rememberName($order);
            $this->tools->rememberOrderOrganization($org);
            unset($expected['Организация_Key']);
            $expected['ЗаказНаПроизводство_Key']=$order['ref_key'];
            $filters[]=['field'=>'ЗаказНаПроизводство_Key','op'=>'eq','value'=>$order['ref_key']];
        }
        foreach (OData::fixedScopeFilters($source) as $field=>$value) {
            $expected[$field]=$value;
            $filters[]=['field'=>$field,'op'=>'eq','value'=>$value];
        }
        $this->odata->requireReportScope($expected);
        $classification=[];
        $selectedKinds=[];
        if ($projectProducts && in_array($purchaseView,['materials','construction','groups'],true)) {
            try {
                if (isset($expected['ВидНоменклатуры_Key'])) {
                    return $reply('Укажите категорию материалов или один вид номенклатуры.',$request);
                }
                $classification=$this->odata->projectPurchaseClassification($expected['Организация_Key']);
                if ($purchaseView!=='groups') {
                    $selectedKinds=array_filter($classification,static fn(array $rule):bool=>$purchaseView==='materials'
                        ?$rule['group']==='materials':$rule['construction']);
                    $this->odata->selectProjectPurchaseKinds(array_keys($selectedKinds));
                }
            } catch (UpstreamError | \InvalidArgumentException $error) { return $reply($error->getMessage(),$request,'none'); }
        }
        $this->tools->showGrouping($source==='purchases_by_supplier' && !isset($request['rank_limit'])
            ?['Организация','Поставщик']:($productionPeriod?['ЗаказНаПроизводство_Key','Номенклатура','ХарактеристикаНоменклатуры_Key']:$expectedDimension));
        if (in_array($source,['settlement_movements','settlement_documents'],true) && $filters===[]) {
            return $reply('Для детализации по документам укажите организацию, контрагента или договор. Период сохранён.',$request);
        }
        $this->tools->useReportFormat($request['excel']);
        if ($request['domain']==='stock_discrepancy') {
            try { return $this->tools->answerStockDiscrepancy($filters,$request['period'])+['report_state'=>$request]; }
            catch (UpstreamError|\InvalidArgumentException $error) { return $reply($error->getMessage(),$request,'none'); }
        }
        // Detailed purchase conversion needs the original quantity, cost and VAT together.
        $fields = self::fields($request,$definition['fields']);
        if ($fields===[]) { return $reply('Запрошенного показателя нет в доступном источнике 1С.',$request); }
        if ($request['previous']!==null) {
            if (!isset($virtual[$source])) {
                return $reply('Сравнение итогов требует виртуальной таблицы 1С. Для списка документов можно запросить каждый период отдельно.',$request);
            }
            return $this->compare($request,$source,$definition,$fields,$filters);
        }
        $limit = min($this->odata->rowLimit(),$request['limit'] ?? 200,in_array($source,['settlement_movements','settlement_documents'],true)?60:200);
        $snapshot=($request['snapshot_now'] ?? false)?new \DateTimeImmutable($request['snapshot_stamp']??'now'):null;
        if ($snapshot!==null) { $request['snapshot_stamp']=$snapshot->format(DATE_ATOM); }
        $data = $this->read($source,$definition,$fields,$filters,$request['period'],$limit,($request['opening'] ?? false) || $request['metric']==='opening',$snapshot);
        if (!isset($data['table_id'])) {
            return $reply('Не удалось получить «'.Report::sourceName($source).'» за '.$this->periodText($request['period'])
                .'. '.($data['error'] ?? 'Публикация 1С не вернула подтверждённые данные.'),$request,'none');
        }
        if ($projectProducts) {
            try { return $this->tools->answerProjectPurchaseProducts($data['table_id'],$request['excel'],$purchaseView,
                $classification,$selectedKinds)+['report_state'=>$request]; }
            catch (UpstreamError|\InvalidArgumentException $error) { return $reply($error->getMessage(),$request,'none'); }
        }
        $ids = [$data['table_id']];
        if ($cashDirection) {
            try { $directional=$this->tools->cashDirectionDetail($data['table_id'],$request['cash_direction']); }
            catch (UpstreamError|\InvalidArgumentException $error) { return $reply($error->getMessage(),$request,'none'); }
            $this->tools->previewTables([$directional]);
            $this->tools->showGrouping('СтатьяДвиженияДенежныхСредств');
            if ($request['excel']) { $this->tools->run('compose_report',['table_ids'=>[$directional]]); }
            return $this->tools->answerFromEvidence()+['report_state'=>$request];
        }
        if ($request['metric']==='net_sales') {
            try { $net=$this->tools->netSales($data['table_id'],$request['include_gross_sales'] ?? false); }
            catch (\InvalidArgumentException $error) { return $reply($error->getMessage(),$request,'none'); }
            $this->tools->previewTables([$net]);
            if ($request['excel']) { $this->tools->run('compose_report',['table_ids'=>[$net]]); }
            return $this->tools->answerFromEvidence()+['report_state'=>$request];
        }
        if (isset($request['rank_limit'])) {
            try { $rank=$this->tools->rankTurnover($data['table_id'],$request['rank_limit']); }
            catch (\InvalidArgumentException $error) { return $reply($error->getMessage(),$request,'none'); }
            $this->tools->previewTables([$rank]);
            if ($request['excel']) { $this->tools->run('compose_report',['table_ids'=>[$rank]]); }
            return $this->tools->answerFromEvidence()+['report_state'=>$request];
        }
        if ($source==='cash_flow' && ($request['metric']==='net_cash' || isset($request['scopes']['organizations']))) {
            $cash=$this->tools->cashSummary($data['table_id']);
            if ($cash!==null) {
                if ($request['metric']==='net_cash') {
                    $ids=[$cash];
                    $this->tools->previewTables($ids);
                } else { array_unshift($ids,$cash); }
            } elseif ($request['metric']==='net_cash') {
                return $reply('Чистый денежный поток не рассчитан. Нужна полная выборка по одной организации с подтверждённой управленческой валютой и направлениями.',$request);
            }
        }
        if ($source==='settlement_movements' && isset($virtual['settlements_period']) && $request['limit']===null) {
            $summarySource = 'settlements_period';
            $summary = $this->read($summarySource,$virtual[$summarySource],array_keys($virtual[$summarySource]['fields']),
                $filters,$request['period'],min(60,$this->odata->rowLimit()));
            if (isset($summary['table_id'])) { $ids[] = $summary['table_id']; }
        } elseif ($request['limit']===null) {
            $sum = array_values(array_intersect($this->odata->moneyFields($source),$fields));
            if ($sum!==[] && !$data['partial'] && $data['row_count']>0 && $this->odata->aggregationCurrency($source)==='RUB') {
                $this->tools->run('summarize_table',['table_id'=>$data['table_id'],'fields'=>$sum]);
            }
        }
        if ($request['excel']) { $this->tools->run('compose_report',['table_ids'=>$ids]); }
        return $this->tools->answerFromEvidence()+['report_state'=>$request];
    }

    public static function fields(array $request,array $available): array
    {
        if (self::source($request)==='purchases_by_project_product') { return array_keys($available); }
        $candidates = match ($request['metric']) {
            'opening'=>['СуммаУпрOpeningBalance','СуммаУпрBalance','СуммаВзаиморасчетовOpeningBalance','КоличествоOpeningBalance','КоличествоBalance','КоличествоСУчетомСерииBalance'],
            'closing'=>['СуммаУпрClosingBalance','СуммаУпрBalance','СуммаВзаиморасчетовClosingBalance','КоличествоClosingBalance','КоличествоBalance','КоличествоСУчетомСерииBalance'],
            'turnover'=>array_values(array_filter(array_keys($available),static fn($f)=>preg_match('/(?:Turnover|Receipt|Expense)$/D',$f))),
            'undiscounted'=>['СтоимостьБезСкидокTurnover'],
            'net_sales'=>['СтоимостьTurnover','НДСTurnover'],
            'quantity'=>array_values(array_filter(array_keys($available),static fn($f)=>str_starts_with($f,'Количество'))),
            default=>null,
        };
        if ($candidates===null || ($request['metric']==='turnover' && in_array($request['domain'],['stock','customer_orders','supplier_orders','production_orders'],true))) {
            return array_keys($available);
        }
        $metrics = array_values(array_intersect($candidates,array_keys($available)));
        if ($metrics===[] || ($request['metric']==='net_sales' && count($metrics)!==2)) { return []; }
        return array_values(array_unique(array_merge(array_keys(array_filter($available,static fn($type)=>$type!=='number')),$metrics)));
    }

    private function read(string $source,array $definition,array $fields,array $filters,array $period,int $limit,bool $opening=false,?\DateTimeImmutable $snapshot=null): array
    {
        [$start,$end] = $period;
        if (isset($definition['function'])) {
            if ($definition['function']==='Balance') {
                $end = $opening ? $start : (new \DateTimeImmutable($end))->modify('+1 day')->format('Y-m-d');
                $start = '';
            }
            if ($snapshot!==null) { $end=$snapshot->format('Y-m-d'); }
            return $this->tools->run('read_virtual',compact('source','fields','filters','start','end','limit','snapshot'));
        }
        $dateField = $source==='settlement_movements' ? 'Period' : 'Date';
        array_push($filters,['field'=>$dateField,'op'=>'ge','value'=>$start.'T00:00:00'],
            ['field'=>$dateField,'op'=>'le','value'=>$end.'T23:59:59']);
        if ($source==='settlement_movements') { $filters[] = ['field'=>'Active','op'=>'eq','value'=>true]; }
        return $this->tools->run('read_rows',compact('source','fields','filters','limit'));
    }

    private function compare(array $request,string $source,array $definition,array $fields,array $filters): array
    {
        $metrics = array_values(array_intersect($fields,$this->odata->numericFields($source)));
        $money = array_values(array_intersect($metrics,$this->odata->moneyFields($source)));
        $net=$request['metric']==='net_sales';
        $netCash=$source==='cash_flow' && $request['metric']==='net_cash';
        $totals = !$net && $money!==[] && $this->odata->aggregationCurrency($source)==='RUB' && $request['detail']===null;
        if ($totals) {
            $money = $request['metric']===null && $source==='sales_by_org' ? ['СтоимостьTurnover','НДСTurnover'] : $money;
            $metrics = $money;
            $fields = $money;
        }
        if ($request['previous'][1]>=$request['period'][0]) {
            return ['text'=>'Периоды сравнения пересекаются. Укажите два отдельных периода.','attachment'=>null,'report_state'=>$request];
        }
        $ids = [];
        foreach ([$request['period'],$request['previous']] as $period) {
            $result = $this->read($source,$definition,$fields,$filters,$period,min(120,$this->odata->rowLimit()),
                ($request['opening']??false)||$request['metric']==='opening');
            if (!isset($result['table_id'])) {
                return ['text'=>'Сравнение не сформировано. Не удалось прочитать «'.Report::sourceName($source).'» за '
                    .$this->periodText($period).'. '.($result['error'] ?? ''),'attachment'=>null,'report_state'=>$request,'context_kind'=>'none'];
            }
            if ($net) {
                try { $ids[]=$this->tools->netSales($result['table_id'],$request['include_gross_sales'] ?? false); }
                catch (\InvalidArgumentException $error) {
                    return ['text'=>$error->getMessage(),'attachment'=>null,'report_state'=>$request,'context_kind'=>'none'];
                }
            } elseif ($netCash) {
                $summary=$this->tools->cashSummary($result['table_id']);
                if ($summary===null) { return ['text'=>'Сравнение чистого денежного потока не рассчитано: нет полной подтверждённой выборки.',
                    'attachment'=>null,'report_state'=>$request,'context_kind'=>'none']; }
                $ids[]=$summary;
            } else { $ids[]=$result['table_id']; }
        }
        if ($netCash) { $metrics=['СуммаЧистогоПотока']; }
        if ($net) { $metrics=($request['include_gross_sales'] ?? false)?['СтоимостьTurnover','НДСTurnover','СтоимостьБезНДС']:['СтоимостьБезНДС']; }
        $report = $this->tools->run('compose_report',['table_ids'=>$ids,'comparison'=>['current_table_id'=>$ids[0],
            'previous_table_id'=>$ids[1],'fields'=>array_slice($metrics,0,8),'mode'=>$totals?'totals':'rows']]);
        if (isset($report['error'])) {
            return ['text'=>'Сравнение не сформировано. '.$report['error'],'attachment'=>null,'report_state'=>$request,'context_kind'=>'none'];
        }
        return $this->tools->answerFromEvidence()+['report_state'=>$request];
    }

    private function periodText(array $period): string { return implode(' — ',$period); }
}

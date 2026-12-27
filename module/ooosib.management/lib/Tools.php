<?php
declare(strict_types=1);
namespace Sib\Management;

final class Tools
{
    public const RANK_HELP = 'Доступен рейтинг покупателей и товаров по сумме продаж и поставщиков по сумме закупок за один период.';
    public const RANK_SOURCES = [
        'sales_by_customer'=>['counterparties','Контрагент_Key','customer_sales_rank','СтоимостьTurnover'],
        'sales_by_product'=>['products','Номенклатура_Key','product_sales_rank','СтоимостьTurnover'],
        'purchases_by_supplier'=>['counterparties','Контрагент_Key','supplier_purchase_rank','СуммаЗакупок'],
    ];

    private array $tables = [];
    private ?array $attachment = null;
    private ?string $clarification = null;
    private array $methodologyNotes = [];
    private bool $failedRead = false;
    private bool $readSucceeded = false;
    private bool $listedSources = false;
    private bool $showSourceList = true;
    private array $resolvedNames = [];
    private array $nameResolutions = [];
    private array $totals = [];
    private array $failedTools = [];
    private ?string $failureMessage = null;
    private bool $comparisonRequired = false;
    private bool $yearOverYear = false;
    private ?array $requestedMonths = null;
    private ?array $report = null;
    private array $reportTableIds = [];
    private ?array $previewIds = null;
    private ?string $groupLabel = null;
    private ?array $organizationFromOrder = null;
    public function __construct(private OData $odata, private bool $allowExport = false) {}
    public function attachment(): ?array { return $this->attachment; }
    public function clarification(): ?string { return $this->clarification; }
    public function methodologyNotes(): array { return array_keys($this->methodologyNotes); }
    public function rowLimit(): int { return $this->odata->rowLimit(); }
    public function sourceIndex(): array
    {
        return ['rows'=>$this->odata->describe(),'virtual'=>$this->odata->describeVirtual()];
    }

    public function requireToolScope(array $resolved): void
    {
        $this->odata->requireReportScope($resolved);
    }

    public function isKnownOrganization(string $name): bool
    {
        return ($this->resolveToolName('organizations',$name)['status']??null)==='resolved';
    }

    private function resolveToolName(string $alias,string $name): array
    {
        return $this->nameResolutions[$alias][$name]??=$this->odata->resolveName($alias,$name);
    }

    public function setToolComparison(bool $compare): void
    {
        $this->comparisonRequired=$compare;
    }

    public function refreshToolTableLabels(string $id): bool
    {
        if (!isset($this->tables[$id])) { return false; }
        if (in_array($this->tables[$id]['source'],['settlement_movements','settlement_documents','cash_accounts'],true)) { return true; }
        $this->tables[$id]=$this->odata->addReferenceLabels($this->tables[$id],false,true);
        return true;
    }
    public function noDataAfterFailure(): bool { return $this->failedRead && !$this->readSucceeded; }
    public function hasEvidence(): bool { return $this->tables !== [] || $this->resolvedNames !== [] || $this->listedSources; }
    public function planningInterrupted(?string $message=null): void
    {
        $this->failedTools['planner'] = true;
        if ($message!==null) { $this->failureMessage=$message; }
    }
    public function answerReport(array $request,callable $guard): array
    {
        if (!empty($request['pending_scope_roles'])) {
            $roles=implode(', ',array_map([Report::class,'sourceName'],$request['pending_scope_roles']));
            return ['text'=>'Укажите название для нового отбора. Справочник — '.$roles.'. Остальные параметры сохранены.',
                'attachment'=>null,'report_state'=>$request,'context_kind'=>'clarification'];
        }
        $direction=$request['cash_direction']??null;
        if ($request['domain']==='cash_flow' &&
            ($direction==='forecast' || in_array($direction,['incoming','outgoing'],true)
                && ManagedReport::source($request)==='cash_flow_by_project')) {
            $text=$direction==='forecast'?'Для платёжного прогноза нужна сверенная методика.':
                'Отдельный итог в запрошенном направлении недоступен. Можно запросить движение денег с отдельными строками прихода и расхода.';
            return ['text'=>$text,'attachment'=>null,'report_state'=>$request,'context_kind'=>'clarification'];
        }
        $required=$request['required_scopes'] ?? [];
        if (isset($request['rank_limit']) && !($request['rank_supported'] ?? false)) {
            return ['text'=>self::RANK_HELP,
                'attachment'=>null,'report_state'=>$request,'context_kind'=>'clarification'];
        }
        if ($required!==$request['scopes'] || ($required===[] && !($request['wide_allowed'] ?? false))) {
            return ['text'=>'Укажите отбор, например организацию или контрагента. Для общего отчёта подтвердите «без отборов».',
                'attachment'=>null,'report_state'=>$request,'context_kind'=>'clarification'];
        }
        if ($request['production_receipts']??false) { return (new ManagedReport($this->odata,$this))->productionReceipts($request,$guard); }
        if ($request['domain']==='management_summary') { return (new ManagementSummary($this->odata,$this))->answer($request,$guard); }
        $source=$request['domain']==='documents'?null:ManagedReport::source($request);
        $documentCollection=in_array($source,['customer_order_documents','supplier_order_documents','production_orders'],true)
            && ($this->odata->describe()[$source]['document_collection'] ?? false);
        if ($request['domain']==='documents' || $documentCollection) {
            if (($request['compare_requested']??false) || $request['previous']!==null) {
                return ['text'=>'Для реестра документов нет сопоставимого числового итога. Запросите обороты по этому виду операций или два списка отдельно.',
                    'attachment'=>null,'report_state'=>$request,'context_kind'=>'clarification'];
            }
            if ($documentCollection) { $request['document_sources']=[$source]; }
            return (new DocumentReport($this->odata,$this))->answer($request,$guard);
        }
        return (new ManagedReport($this->odata,$this))->answer($request);
    }

    public function answerProjectPurchaseProducts(string $tableId,bool $excel,?string $view=null,array $classification=[],array $selectedKinds=[]): array
    {
        $table=$this->tables[$tableId]??null;
        if (($table['source']??null)!=='purchases_by_project_product' || $table['partial']) {
            throw new \InvalidArgumentException('Детализация закупок требует полной выборки по проекту и организации.');
        }
        $names=$this->odata->projectPurchaseProducts(array_column($table['rows'],'Номенклатура_Key'));
        $kindFilter=array_column(Report::filters($table),'value','field')['ВидНоменклатуры_Key']??null;
        $seen=[];
        $groups=[];
        $withoutUnits=0;
        $withoutProduct=0;
        $groupLabels=['materials'=>'Материалы','equipment'=>'Оборудование','goods'=>'Товары','services'=>'Услуги',
            'own_intermediates'=>'Собственные полуфабрикаты','finished_goods'=>'Готовая продукция','tolling_materials'=>'Давальческие материалы'];
        $isDecimal=static fn(mixed $value):bool=>(is_string($value)||is_int($value))
            && preg_match('/^-?[0-9]{1,15}(?:\.[0-9]{1,6})?$/D',(string)$value)===1;
        foreach ($table['rows'] as &$row) {
            $key=strtolower((string)$row['Номенклатура_Key']);
            if (isset($seen[$key]) || !isset($names[$key])) { throw new UpstreamError('response','1С'); }
            $seen[$key]=true;
            $product=$names[$key];
            $emptyProduct=$product['empty_reference']??false;
            if ($emptyProduct) { $withoutProduct++; }
            if ($kindFilter!==null && $product['kind_ref']!==$kindFilter) { throw new UpstreamError('scope_mismatch','1С'); }
            if ($selectedKinds!==[] && !isset($selectedKinds[$product['kind_ref']])) { throw new UpstreamError('scope_mismatch','1С'); }
            $amount=$row['КоличествоTurnover'];
            $factor=$product['factor'];
            $quantity=null;
            if ($product['unit']!==null && $isDecimal($amount) && $isDecimal($factor) && bccomp((string)$factor,'0',6)>0) {
                $quantity=rtrim(rtrim(bcmul((string)$amount,(string)$factor,12),'0'),'.');
            }
            if ($quantity===null) { $withoutUnits++; }
            $row=['Номенклатура'=>$product['name'],'ВидНоменклатуры'=>$product['kind']??'Вид не указан',
                'СтоимостьTurnover'=>$row['СтоимостьTurnover'],'НДСTurnover'=>$row['НДСTurnover'],
                'КоличествоВБазовыхЕдиницах'=>$quantity,'БазоваяЕдиница'=>$quantity===null?null:$product['unit']];
            if ($view==='groups') {
                $group=$emptyProduct?'no_product':($classification[$product['kind_ref']]['group']??null);
                $row['КатегорияЗакупок']=$emptyProduct?'Без номенклатуры':($groupLabels[$group]??'Вид вне профиля');
                $groups[$group??'unclassified'][]=$row;
            } elseif ($view==='kinds') {
                if ($emptyProduct) { $row['ВидНоменклатуры']='Без номенклатуры'; }
                $groups[$product['kind_ref']][]=$row;
            }
        }
        unset($row);
        $table['number_fields']=['СтоимостьTurnover','НДСTurnover','КоличествоВБазовыхЕдиницах'];
        $kindNote=match($view) {
            'materials'=>'Применён отбор «Материалы» по профилю организации.',
            'construction'=>'Применён отбор «Строительные материалы» по профилю организации.',
            'groups'=>'Категории определены по профилю организации.',
            'kinds'=>'Итоги показаны по видам номенклатуры.',
            default=>$kindFilter===null?'Суммы материалов отдельно не рассчитаны.':'Применён только указанный вид номенклатуры.',
        };
        $table['methodology_note']=trim(($table['methodology_note']??'').' Вид номенклатуры приведён по справочнику. '.$kindNote);
        if ($withoutProduct>0) { $table['methodology_note'].=' Строки с пустой ссылкой номенклатуры сохранены в денежных итогах отдельно, без классификации и количества: '.$withoutProduct.'.'; }
        if ($withoutUnits>0) { $table['methodology_note'].=' Количество в базовых единицах не подтверждено у позиций: '.$withoutUnits.'.'; }
        $this->tables[$tableId]=$table;
        if ($table['rows']!==[]) {
            $amounts=$this->summarize($tableId,['СтоимостьTurnover','НДСTurnover'])['amounts'];
            $this->tables[$tableId]['total_row']=['Номенклатура'=>'Итого']+$amounts;
        }
        $preview=$tableId;
        $tables=[$tableId];
        if ($groups!==[]) {
            $summary=[];
            foreach ($groups as $rows) {
                $amounts=$this->sumMoney(array_replace($table,['rows'=>$rows]),['СтоимостьTurnover','НДСTurnover']);
                $field=$view==='groups'?'КатегорияЗакупок':'ВидНоменклатуры';
                $summary[]=[$field=>$rows[0][$field],'Позиции'=>count($rows)]+$amounts;
            }
            $preview='table_'.(count($this->tables)+1);
            $totalRow=[$field=>'Итого']+$this->totals[$tableId]['amounts'];
            $this->tables[$preview]=array_replace($table,['rows'=>$summary,'row_count'=>count($summary),
                'display_rows'=>count($summary),'total_row'=>$totalRow,'number_fields'=>['Позиции','СтоимостьTurnover','НДСTurnover']]);
            $this->totals[$preview]=$this->totals[$tableId];
            array_unshift($tables,$preview);
        }
        $this->previewTables([$preview]);
        if ($excel) { $this->compose($tables,null); }
        return $this->answerFromEvidence();
    }

    public function answerAccountingReference(array $request,callable $guard): array
    {
        $reply=static fn(string $text):array=>['text'=>$text,'attachment'=>null];
        $describe=static fn(array $account):string=>$account['Code'].' — '.Report::publicText($account['Description'])
            .($account['OffBalance']?' (забалансовый)':'');
        $normalize=static fn(string $name):string=>str_replace('ё','е',mb_strtolower(trim(preg_replace('/\s+/u',' ',$name)??'')));
        try {
            $guard();
            $chart=$this->odata->accountingChart(true);
            if ($request['kind']==='chart') {
                if ($chart===[]) { return $reply('1С не вернула действующие счета.'); }
                $lines=array_map($describe,array_slice($chart,0,15));
                if (count($chart)>15) {
                    $lines[]='Первые 15 из '.count($chart).'. Для поиска укажите код счёта или название в кавычках.';
                }
                return $reply(implode("\n",['Бухгалтерский план счетов',...$lines]));
            }
            if ($request['kind']==='name') {
                $name=$normalize($request['query']);
                if (mb_strlen($name)<2) { return $reply('Укажите хотя бы два символа названия счёта.'); }
                $matches=array_filter($chart,static fn(array $row):bool=>str_contains($normalize($row['Description']),$name));
                $exact=array_filter($matches,static fn(array $row):bool=>$normalize($row['Description'])===$name);
                if ($exact!==[]) { $matches=$exact; }
            } else {
                $matches=array_filter($chart,static fn(array $row):bool=>mb_strtoupper($row['Code'])===$request['query']);
            }
            if ($matches===[]) { return $reply('В действующем плане 1С подходящий счёт не найден.'); }
            if (count($matches)>1) {
                return $reply(implode("\n",['Уточните код счёта.',...array_map($describe,array_slice($matches,0,8))]));
            }
            $account=reset($matches);
            $label=$describe($account);
            if ($request['kind']!=='subconto') { return $reply($label); }
            $guard();
            $dimensions=$this->odata->accountingSubconto($account['Ref_Key']);
            if ($dimensions===[]) { return $reply($label."\nНа самом счёте субконто не настроены."); }
            $lines=array_map(static fn(array $dimension):string=>'• '.$dimension['name']
                .($dimension['turnovers_only']?' (только обороты)':''),$dimensions);
            return $reply(implode("\n",[$label,'Виды субконто',...$lines]));
        } catch (UpstreamError | \InvalidArgumentException $error) {
            return $reply($error->getMessage());
        }
    }

    public function answerAccounting(array $plan,callable $guard): array
    {
        $question=static fn(string $text): array=>['text'=>$text,'attachment'=>null,
            'report_state'=>$plan,'context_kind'=>'clarification'];
        if (empty($plan['organization'])) { return $question('Укажите одну организацию для бухгалтерского отчёта.'); }
        if ((!in_array($plan['report'],['statement','matrix','settlement_accounts'],true) || ($plan['axes'] ?? [])!==[]
            || ($plan['expanded'] ?? false) || ($plan['report']==='statement' && !empty($plan['subledger'])))
            && empty($plan['account_code'])) {
            return $question('Укажите точный код счёта или субсчёта.');
        }
        if ($plan['period']===null) { return $question('Укажите период бухгалтерского отчёта.'); }
        if ($plan['report']==='matrix' && !empty($plan['matrix_scope']) && !empty($plan['account_code'])) {
            return $question('Уточните отбор: укажите один счёт для любой стороны либо отдельно Дт и Кт.');
        }
        $guard();
        $organization=$this->odata->resolveAccountingOrganization($plan['organization']);
        if ($organization['status']!=='resolved') {
            return ['text'=>'Уточните полное или краткое название организации из справочника 1С.',
                'attachment'=>null,'report_state'=>array_replace($plan,['awaiting'=>['filters'=>['organizations']]]),
                'context_kind'=>'clarification'];
        }
        $match=$organization['match'];
        if (!Report::isGuid($match['ref_key'] ?? null)) {
            return $question('В запросе 1С не удалось подтвердить организацию.');
        }
        $this->odata->requireReportScope(['Организация_Key'=>$match['ref_key']]);
        $subledger=[];
        $requested=$plan['subledger']??[];
        $catalogs=['counterparties','contracts'];
        if ($requested!==[] && (!in_array($plan['report'],['by_account','analysis','card','matrix','settlement_accounts'],true)
            || array_diff(array_keys($requested),$catalogs)!==[])) {
            return $question('Для отбора по субконто укажите бухгалтерский счёт и точный вид отчёта.');
        }
        foreach ($catalogs as $catalog) {
            if (!isset($requested[$catalog])) { continue; }
            $name=$requested[$catalog];
            $guard();
            $choice=$catalog==='contracts'
                ?$this->odata->resolveAccountingContract($name,$match['ref_key'],$subledger['counterparties']['ref_key']??null)
                :$this->odata->resolveName($catalog,$name);
            if ($choice['status']!=='resolved') {
                return $question($catalog==='counterparties'?'Уточните точное наименование контрагента.':'Уточните точное наименование договора.');
            }
            $subledger[$catalog]=$choice['match'];
        }
        $ledger=new AccountingLedger($this->odata);
        try {
            $data=match ($plan['report']) {
                'by_account'=>$ledger->byCode($match['ref_key'],$plan['period'],$plan['account_code'],$plan['axes'] ?? [],$plan['expanded']??false,$subledger),
                'analysis'=>$ledger->analysis($match['ref_key'],$plan['period'],$plan['account_code'],$guard,$subledger),
                'card'=>$ledger->card($match['ref_key'],$plan['period'],$plan['account_code'],$guard,$subledger),
                'matrix'=>$ledger->matrix($match['ref_key'],$plan['period'],$plan['matrix_scope']??
                    (empty($plan['account_code'])?[]:['either'=>$plan['account_code']]),$subledger,$guard),
                'settlement_accounts'=>$ledger->settlementAccounts($match['ref_key'],$plan['period'],$subledger,$guard),
                'statement'=>$ledger->statement($match['ref_key'],$plan['period']),
                default=>throw new \InvalidArgumentException('Уточните вид бухгалтерского отчёта.'),
            };
        } catch (\InvalidArgumentException $error) {
            return $question($error->getMessage());
        }
        $guard();
        return AccountingLedger::response($data,$match['name'],$plan['period'],$plan['excel'])
            +['report_state'=>$plan,'context_kind'=>'report'];
    }

    public function useReportFormat(bool $excel): void { $this->allowExport = $excel; }
    public function showGrouping(string|array|null $fields): void
    {
        $this->groupLabel=$fields===null ? null : implode(' · ',array_map([Report::class,'fieldName'],(array)$fields));
    }
    public function showSourceList(bool $show): void { $this->showSourceList = $show; }
    public function previewTables(array $ids): void { $this->previewIds=$ids; }
    public function rememberName(array $match): void { $this->resolvedNames[$match['ref_key']] = $match['name']; }
    public function rememberOrderOrganization(array $match): void { $this->organizationFromOrder=$match; }

    public function answerStockDiscrepancy(array $filters,array $period): array
    {
        $table=$this->remember((new StockDiscrepancy($this->odata))->read($filters,$period));
        if ($this->allowExport && $table['row_count']>0) { $this->compose([$table['table_id']],null); }
        return $this->answerFromEvidence();
    }

    public function rankTurnover(string $tableId,int $limit): string
    {
        $table=$this->tables[$tableId] ?? null;
        if ($table===null || !isset(self::RANK_SOURCES[$table['source']])
            || $table['currency']!=='RUB' || $limit<1 || $limit>20 || $table['partial'] || $table['rows']===[]) {
            throw new \InvalidArgumentException('Рейтинг не рассчитан. Нужна полная непустая выборка в управленческих рублях.');
        }
        [$catalog,$field,$source,$measure]=self::RANK_SOURCES[$table['source']];
        $labelField=$field.'_Название';
        $organization=null;
        foreach (Report::filters($table) as $filter) {
            if (($filter['field'] ?? '')==='Организация_Key' && ($filter['op'] ?? '')==='eq') { $organization=$filter['value']; }
        }
        $rows=[];
        foreach ($table['rows'] as $row) {
            $key=is_string($row[$field] ?? null)?strtolower($row[$field]):null;
            $value=$row['СтоимостьTurnover'] ?? null;
            if (!Report::isGuid($organization) || strtolower((string)($row['Организация_Key'] ?? ''))!==strtolower($organization) ||
                !Report::isGuid($key) || $key==='00000000-0000-0000-0000-000000000000' || isset($rows[$key]) ||
                (!is_string($value) && !is_int($value)) || !preg_match('/^-?[0-9]{1,15}(?:\.[0-9]{1,6})?$/D',(string)$value)) {
                throw new \InvalidArgumentException('Рейтинг не рассчитан. Обнаружен неопределённый участник, повторённый разрез или несовместимая сумма.');
            }
            $rows[$key]=(string)$value;
        }
        uksort($rows,static fn($a,$b)=>bccomp($rows[$b],$rows[$a],6) ?: strcmp($a,$b));
        $selected=array_slice($rows,0,$limit,true);
        $names=[];
        foreach ($table['rows'] as $row) {
            $key=strtolower($row[$field]);
            if (isset($selected[$key]) && !empty($row[$labelField])) {
                $names[$key]=$row[$labelField];
            }
        }
        try {
            foreach (array_chunk(array_keys(array_diff_key($selected,$names)),12) as $keys) {
                $names += $this->odata->resolveRefs($catalog,$keys);
            }
        } catch (\Exception) {
            throw new \InvalidArgumentException('Рейтинг не рассчитан. Не удалось получить наименования участников.');
        }
        $ranked=[];
        $rank=0;$previous=null;
        foreach ($selected as $key=>$value) {
            if (empty($names[$key])) {
                throw new \InvalidArgumentException('Рейтинг не рассчитан. Не удалось получить наименование одного из участников.');
            }
            if ($previous===null || bccomp($previous,$value,6)!==0) { $rank=count($ranked)+1; }
            $ranked[]=['Место'=>$rank,$labelField=>$names[$key],$measure=>$value];
            $previous=$value;
        }
        $next=array_slice($rows,$limit,1);
        $note='Суммы отсортированы по убыванию в пределах одной организации. Проверено позиций: '.count($rows).'.';
        if ($next!==[] && bccomp((string)end($selected),(string)reset($next),6)===0) {
            $note.=' За границей списка есть позиции с такой же суммой.';
        }
        $id='table_'.(count($this->tables)+1);
        $this->tables[$id]=array_replace($table,[
            'source'=>$source,
            'rows'=>$ranked,'row_count'=>count($ranked),'number_fields'=>['Место',$measure],
            'display_rows'=>$limit,'methodology_note'=>trim(($table['methodology_note']??'').' '.$note),
        ]);
        return $id;
    }

    public function netSales(string $tableId,bool $includeGross=false): string
    {
        $table=$this->tables[$tableId] ?? null;
        if ($table===null || !in_array($table['source'],['sales_by_org','sales_by_customer','sales_by_project','sales_by_product','sales_by_department'],true)
            || $table['currency']!=='RUB' || $table['partial'] || $table['rows']===[]) {
            throw new \InvalidArgumentException('Стоимость без НДС не рассчитана. Нужна полная непустая выборка в управленческих рублях.');
        }
        foreach ($table['rows'] as &$row) {
            $gross=$row['СтоимостьTurnover'] ?? null;
            $vat=$row['НДСTurnover'] ?? null;
            foreach ([$gross,$vat] as $value) {
                if ((!is_string($value) && !is_int($value)) || !preg_match('/^-?[0-9]{1,15}(?:\.[0-9]{1,6})?$/D',(string)$value)) {
                    throw new \InvalidArgumentException('Стоимость без НДС не рассчитана. В строке нет совместимой стоимости или НДС.');
                }
            }
            $row['СтоимостьБезНДС']=bcsub((string)$gross,(string)$vat,6);
            if (!$includeGross) { unset($row['СтоимостьTurnover'],$row['НДСTurnover']); }
        }
        unset($row);
        $id='table_'.(count($this->tables)+1);
        $table['source']='net_'.$table['source'];
        $table['number_fields']=$includeGross?['СтоимостьTurnover','НДСTurnover','СтоимостьБезНДС']:['СтоимостьБезНДС'];
        $breakdownNote=in_array($table['source'],['net_sales_by_product','net_sales_by_department'],true)
            ? ' '.($table['methodology_note'] ?? '') : '';
        $table['methodology_note']='Стоимость продаж по регистру за вычетом НДС. Формула сверена со строкой реализации '
            .'на контрольной неделе. Отдельные случаи возвратов и корректировок ещё требуют сверки.' . $breakdownNote;
        $this->tables[$id]=$table;
        return $id;
    }

    /** Validate the entire bounded register result before selecting a cash direction. */
    private function cashDirections(string $tableId): ?array
    {
        $table=$this->tables[$tableId] ?? null;
        if (($table['source'] ?? '')!=='cash_flow' || $table['partial'] || $table['rows']===[] || $table['currency']!=='RUB') { return null; }
        $scope=Report::filters($table);
        $companies=array_values(array_filter($scope,static fn($f)=>($f['field'] ?? '')==='Организация_Key' && ($f['op'] ?? '')==='eq'));
        if (count($companies)!==1 || !Report::isGuid($companies[0]['value'] ?? null)) { return null; }
        $amounts=['приход'=>'0.000000','расход'=>'0.000000'];
        $rows=['приход'=>[],'расход'=>[]];
        $seen=[];
        foreach ($table['rows'] as $row) {
            $amount=$row['СуммаУпрTurnover'] ?? null;
            $direction=mb_strtolower((string)($row['ПриходРасход'] ?? ''));
            if (!preg_match('/(?:^|\.)(приход|расход)$/u',$direction,$match) || !is_scalar($amount) ||
                !preg_match('/^-?[0-9]{1,15}(?:\.[0-9]{1,6})?$/D',(string)$amount) ||
                strtolower((string)($row['Организация_Key'] ?? ''))!==strtolower($companies[0]['value'])) {
                return null;
            }
            $article=$row['СтатьяДвиженияДенежныхСредств_Key']??null;
            if (!array_key_exists('СтатьяДвиженияДенежныхСредств_Key',$row) || ($article!==null && !Report::isGuid($article))) { return null; }
            $key=$match[1].':'.strtolower($article??'00000000-0000-0000-0000-000000000000');
            if (isset($seen[$key])) { return null; }
            $seen[$key]=true;
            $amounts[$match[1]]=bcadd($amounts[$match[1]],(string)$amount,6);
            $rows[$match[1]][]=$row;
        }
        return [$table,$amounts,$rows];
    }

    public function cashSummary(string $tableId): ?string
    {
        $validated=$this->cashDirections($tableId);
        if ($validated===null) { return null; }
        [$table,$amounts,$buckets]=$validated;
        $incoming=$buckets['приход']!==[]?$amounts['приход']:null;
        $outgoing=$buckets['расход']!==[]?$amounts['расход']:null;
        $metrics=Report::cashTotals($incoming,$outgoing);
        $payments=$metrics['СуммаПлатежей'];
        $company=$table['rows'][0];
        $row=array_intersect_key($company,array_flip(['Организация_Key','Организация_Key_Название']))+$metrics;
        $id='table_'.(count($this->tables)+1);
        $this->tables[$id]=array_replace($table,['source'=>'cash_flow_summary','rows'=>[$row],'row_count'=>1,
            'dimensions'=>['Организация'],'number_fields'=>array_keys($metrics),
            'methodology_note'=>'Поток в управленческих рублях. Внутренние переводы отдельно не исключены.'
                .($incoming===null || $payments===null?' Не подтверждены оба направления; отсутствующая строка не заменяется нулём.':'')]);
        return $id;
    }

    public function cashDirectionDetail(string $tableId,string $direction): string
    {
        if (!in_array($direction,['incoming','outgoing'],true)) {
            throw new \InvalidArgumentException('Укажите направление движения денег.');
        }
        $validated=$this->cashDirections($tableId);
        if ($validated===null) {
            throw new \InvalidArgumentException('Расшифровка не рассчитана: нужна полная непустая выборка по одной организации с подтверждёнными направлениями и суммами.');
        }
        [$table,$amounts,$buckets]=$validated;
        $key=$direction==='incoming'?'приход':'расход';
        $label=$direction==='incoming'?'Приход':'Расход';
        $rows=$buckets[$key];
        $field='СтатьяДвиженияДенежныхСредств_Key';
        $nameField=$field.'_Название';
        $names=[];
        $missing=[];
        foreach ($rows as $row) {
            $ref=$row[$field]??null;
            if (!Report::isGuid($ref)) {
                throw new \InvalidArgumentException('Расшифровка не рассчитана: не подтверждена ссылка на статью ДДС.');
            }
            $ref=strtolower($ref);
            if ($ref==='00000000-0000-0000-0000-000000000000') { $names[$ref]='Без статьи'; }
            elseif (!empty($row[$nameField])) { $names[$ref]=$row[$nameField]; }
            else { $missing[$ref]=true; }
        }
        foreach (array_chunk(array_keys(array_diff_key($missing,$names)),min(12,$this->rowLimit())) as $refs) {
            $names+=$this->odata->resolveRefs('cash_articles',$refs);
        }
        $total=$amounts[$key];
        // Preserve the director summary convention: payments are displayed as a positive net amount.
        $reverse=$direction==='outgoing' && bccomp($total,'0',6)<0;
        if ($reverse) { $total=bcsub('0',$total,6); }
        foreach ($rows as &$row) {
            $ref=strtolower($row[$field]);
            if (empty($names[$ref])) {
                throw new \InvalidArgumentException('Расшифровка не рассчитана: не удалось подтвердить название статьи ДДС.');
            }
            $row[$nameField]=$names[$ref];
            $row['ПриходРасход']=$label;
            if ($reverse) { $row['СуммаУпрTurnover']=bcsub('0',(string)$row['СуммаУпрTurnover'],6); }
        }
        unset($row);
        $table['filters']['conditions'][]=['field'=>'ПриходРасход','op'=>'eq','value'=>$label];
        $table['source']=$direction==='incoming'?'cash_flow_incoming':'cash_flow_outgoing';
        $table['rows']=$rows;
        $table['row_count']=count($rows);
        $table['methodology_note']=trim(($table['methodology_note']??'').' Отобрано одно направление полного оборота по статьям ДДС. Внутренние переводы отдельно не исключены.');
        $id='table_'.(count($this->tables)+1);
        if ($rows!==[]) {
            $table['total_row']=[$nameField=>'Итого','СуммаУпрTurnover'=>$total];
            $this->totals[$id]=['currency'=>'RUB','amounts'=>['СуммаУпрTurnover'=>$total]];
        }
        $this->tables[$id]=$table;
        return $id;
    }

    public function requireComparison(string $request,?\DateTimeImmutable $today=null): void
    {
        $this->yearOverYear = (bool)preg_match('/прошлого\s+года|предыдущего\s+года|год\s+к\s+году/iu',$request);
        $this->comparisonRequired = $this->yearOverYear || (bool)preg_match('/сравн|аналогичн|динамик/iu',$request);
        $this->requestedMonths = null;
        if (!$this->yearOverYear || !preg_match('/(?:этого|текущего)\s+года/iu',$request) ||
            preg_match('/\b\d{1,2}\s*(?:[–—-]|по)\s*\d{1,2}\b/u',$request)) { return; }
        $names = ['январ[ьяе]','феврал[ьяе]','март[ае]?','апрел[ьяе]','ма[йяе]','июн[ьяе]',
            'июл[ьяе]','август[ае]?','сентябр[ьяе]','октябр[ьяе]','ноябр[ьяе]','декабр[ьяе]'];
        $found = [];
        foreach ($names as $i=>$name) {
            if (preg_match('/(?<!\p{L})'.$name.'(?!\p{L})/iu',$request)) { $found[] = $i+1; }
        }
        if (count($found)!==1) { return; }
        $year = (int)($today ?? new \DateTimeImmutable('today'))->format('Y');
        $bounds = static function(int $y,int $month): array {
            $first = new \DateTimeImmutable(sprintf('%04d-%02d-01',$y,$month));
            return ['first'=>$first->format('Y-m-d'),'last'=>$first->modify('last day of this month')->format('Y-m-d')];
        };
        $this->requestedMonths = [$bounds($year,$found[0]),$bounds($year-1,$found[0])];
    }
    public function needsComparison(): bool { return $this->comparisonRequired; }
    public function hasPreparedReport(): bool { return $this->report !== null; }
    public function plannedMonthInstructions(): string
    {
        if ($this->requestedMonths === null) { return ''; }
        [$a,$b] = $this->requestedMonths;
        return ' Для этого запроса PHP определил точные периоды сравнения: текущий '.$a['first'].' — '.$a['last']
            .', предыдущий '.$b['first'].' — '.$b['last'].'.';
    }

    public function standardMonthlySales(string $request,bool $requirePinned=true): ?array
    {
        if (($requirePinned && $this->requestedMonths === null) || !preg_match(
            '/^\s*(?:покажи(?:те)?|выведи)\s+продажи\s+(?:по\s+организации\s+)?([«»"\p{L}\p{N}\s._-]{2,100}?)\s+за\s+\p{L}+\s+(?:этого|текущего)\s+года\s*[,.;]?\s*сравни(?:те)?\s+(?:(?:их|его|результат)\s+)?с\s+(?:аналогичным|тем\s+же)\s+месяцем\s+(?:прошлого|предыдущего)\s+года(?:\s+и\s+(?:выгрузи(?:те)?|сохрани)\s+в\s+(?:excel|xlsx|эксель|эксел))?[.!?]?\s*$/iu',
            $request,$match)) {
            return null;
        }
        if (preg_match('/\b(?:контрагент\pL*|поставщик\pL*|покупател\pL*|договор\pL*|проект\pL*)\b/iu',$match[1])) {
            return null;
        }
        return ['source'=>'sales_by_org','fields'=>['СтоимостьTurnover','НДСTurnover'],'filters'=>[],
            'mode'=>'totals','organization_name'=>preg_replace('/^[\s«»"]+|[\s«»"]+$/u','',$match[1])];
    }

    public static function definitions(int $rowLimit = 1000): array
    {
        $str = ['type'=>'string'];
        $filters = ['type'=>'array','items'=>['type'=>'object','properties'=>[
            'field'=>$str,'op'=>['type'=>'string','enum'=>['eq','ne','gt','ge','lt','le']],
            'value'=>['description'=>'Тип из list_sources. Числа задавай десятичной строкой, дата YYYY-MM-DDTHH:MM:SS.'],
        ],'required'=>['field','op','value'],'additionalProperties'=>false]];
        $tool = static fn($name,$description,$props,$required) => [
            'type'=>'function','function'=>['name'=>$name,'description'=>$description,
            'parameters'=>['type'=>'object','properties'=>(object)$props,'required'=>$required,'additionalProperties'=>false]]
        ];
        return [
            $tool('list_sources','Список разрешённых источников и полей УПП, их смысл и допустимые фильтры.',[],[]),
            $tool('resolve_name','Найди объект справочника по названию. Для каждого названного пользователем объекта получи ref_key этой функцией. Если пользователь уточняет выбор по предыдущему ответу, возьми выбранное название из истории.',[
                'source'=>$str,'name'=>$str
            ],['source','name']),
            $tool('resolve_refs','Расшифруй до 12 ссылок одного разрешённого справочника или документов до наименований или номеров.',[
                'source'=>$str,'ref_keys'=>['type'=>'array','items'=>$str,'maxItems'=>12]
            ],['source','ref_keys']),
            $tool('read_rows','Выборка строк. partial=true означает неполную выборку; не выдавай её за итог.',[
                'source'=>$str,'fields'=>['type'=>'array','items'=>$str],'filters'=>$filters,
                'limit'=>['type'=>'integer','minimum'=>1,'maximum'=>$rowLimit],
                'skip'=>['type'=>'integer','minimum'=>0,'maximum'=>10000]
            ],['source','fields','filters','limit']),
            $tool('read_virtual','Серверные остатки/обороты 1С из virtual_sources. Balance: start пустая строка, end дата на начало дня. Turnovers: start/end даты YYYY-MM-DD, обе включительно. В filters только eq. Если partial=true, итог неполный.',[
                'source'=>$str,'fields'=>['type'=>'array','items'=>$str],'filters'=>$filters,
                'start'=>$str,'end'=>$str,'limit'=>['type'=>'integer','minimum'=>1,'maximum'=>$rowLimit],
            ],['source','fields','filters','start','end','limit']),
            $tool('summarize_table','Рассчитай сумму в рублях из уже прочитанной полной таблицы. Разрешены только денежные поля продаж, закупок и денежных остатков. Количества, разные валюты и неполные выборки не суммируются.',[
                'table_id'=>$str,'fields'=>['type'=>'array','items'=>$str,'maxItems'=>4],
            ],['table_id','fields']),
            $tool('compare_virtual','Основной инструмент сравнения: PHP прочитает оба периода и соберёт отчёт. Для продаж по организации: sales_by_org, СтоимостьTurnover, mode=totals. Передай имя организации в organization_name. Если даты уже определил PHP, не передавай их повторно.',[
                'source'=>$str,'fields'=>['type'=>'array','items'=>$str,'maxItems'=>8],'filters'=>$filters,
                'mode'=>['type'=>'string','enum'=>['totals','rows']],'organization_name'=>$str,
                'current_start'=>$str,'current_end'=>$str,'previous_start'=>$str,'previous_end'=>$str,
            ],['source','fields','filters','mode']),
            $tool('export_table','При запросе Excel для одного обычного среза приложи ранее полученную таблицу по её table_id. Для сравнения и нескольких срезов вызывай compose_report.',[
                'table_id'=>$str
            ],['table_id']),
            $tool('compose_report','Собери управленческий отчёт из полученных таблиц. Для сравнения сначала получи два периода с одинаковыми полями и отбором, затем передай оба ID. mode=totals для разрешённых сумм в рублях, mode=rows для сопоставления одинаковых разрезов. Для обычного отчёта из нескольких таблиц не передавай comparison.',[
                'table_ids'=>['type'=>'array','items'=>$str,'minItems'=>1,'maxItems'=>4],
                'comparison'=>['type'=>'object','properties'=>[
                    'current_table_id'=>$str,'previous_table_id'=>$str,
                    'fields'=>['type'=>'array','items'=>$str,'minItems'=>1,'maxItems'=>8],
                    'mode'=>['type'=>'string','enum'=>['totals','rows']],
                ],'required'=>['current_table_id','previous_table_id','fields','mode'],'additionalProperties'=>false],
            ],['table_ids']),
        ];
    }

    private function arg(array $a, string $key, string $type): mixed
    {
        $v = $a[$key] ?? null;
        if (gettype($v) !== $type || ($type === 'array' && !array_is_list($v))) {
            throw new \InvalidArgumentException('Некорректный аргумент ' . $key);
        }
        return $v;
    }

    private function limit(array $a): int
    {
        $requested = $this->arg($a,'limit','integer');
        if ($requested < 1 || $requested > 1000) { throw new \InvalidArgumentException('Некорректный лимит строк'); }
        return min($requested,$this->rowLimit());
    }

    public function exactProject(string $name): ?array
    {
        try { return $this->odata->exactProject($name); }
        catch (UpstreamError|\InvalidArgumentException) { return null; }
    }

    public function sameCatalogueObject(string $role,string $left,string $right,callable $guard): ?array
    {
        $positions=[];
        foreach ([$left,$right] as $name) {
            $guard();
            $found=$this->run('resolve_name',['source'=>$role,'name'=>$name]);
            $match=$found['match']??null;
            if (($found['status']??null)!=='resolved' || !Report::isGuid($match['ref_key']??null)) { return null; }
            $positions[]=$match;
        }
        return strcasecmp($positions[0]['ref_key'],$positions[1]['ref_key'])===0?$positions[0]:null;
    }

    public function run(string $name, array $a): array
    {
        try {
            switch ($name) {
                case 'list_sources':
                    $this->listedSources = true;
                    return ['sources'=>$this->odata->describe(),'virtual_sources'=>$this->odata->describeVirtual()];
                case 'resolve_name':
                    $alias = $this->arg($a,'source','string');
                    $input = $this->arg($a,'name','string');
                    $r = $this->resolveToolName($alias,$input);
                    if (in_array($r['status'],['ambiguous','refine'],true)) {
                        $names = array_values(array_unique(array_map([self::class,'textLine'],array_column($r['candidates'],'name'))));
                        $this->clarification = 'Уточните название «'.self::textLine($input).'» в справочнике '.$alias.'.';
                        if ($names !== []) {
                            $this->clarification .= "\nВарианты выбора:";
                            foreach ($names as $i=>$candidate) { $this->clarification .= "\n".($i+1).'. '.$candidate; }
                        }
                        if (count($names) < count($r['candidates'])) {
                            $this->clarification .= "\nЕсть одинаковые названия. Укажите точный идентификатор карточки, если он известен.";
                        }
                    }
                    if ($r['status'] === 'not_found') {
                        $this->clarification = 'Не удалось однозначно найти «'.self::textLine($input).'». Уточните написание или укажите точное название из 1С.';
                    }
                    if ($r['status'] === 'resolved') {
                        $this->rememberName($r['match']);
                    }
                    return $r;
                case 'resolve_refs':
                    return ['names'=>$this->odata->resolveRefs($this->arg($a,'source','string'),$this->arg($a,'ref_keys','array'))];
                case 'read_rows':
                    $r = $this->odata->read($this->arg($a,'source','string'), $this->arg($a,'fields','array'),
                        $this->arg($a,'filters','array'), $this->limit($a),
                        isset($a['skip']) ? $this->arg($a,'skip','integer') : 0);
                    $note = $this->odata->methodology($r['source']);
                    if ($note !== null) {
                        $r['methodology_note'] = $note;
                        $this->methodologyNotes[$note] = true;
                    }
                    return $this->remember($r);
                case 'read_virtual':
                    return $this->readVirtual($this->arg($a,'source','string'),$this->arg($a,'fields','array'),
                        $this->arg($a,'filters','array'),$this->arg($a,'start','string'),$this->arg($a,'end','string'),$this->limit($a),
                        ($a['snapshot'] ?? null) instanceof \DateTimeImmutable?$a['snapshot']:null);
                case 'compare_virtual':
                    return $this->compareVirtual($a);
                case 'summarize_table':
                    return $this->summarize($this->arg($a,'table_id','string'),$this->arg($a,'fields','array'));
                case 'export_table':
                    if (!$this->allowExport) { throw new \InvalidArgumentException('Excel не запрошен пользователем'); }
                    if ($this->comparisonRequired) {
                        throw new \InvalidArgumentException('Для сравнения двух периодов вызови compose_report после получения обеих таблиц.');
                    }
                    $id = $this->arg($a,'table_id','string');
                    if (!isset($this->tables[$id])) { throw new \InvalidArgumentException('Таблица не найдена в текущем запросе'); }
                    $this->compose([$id],null);
                    return ['status'=>'prepared','partial'=>$this->tables[$id]['partial'],'row_count'=>$this->tables[$id]['row_count']];
                case 'compose_report':
                    return $this->compose($this->arg($a,'table_ids','array'),$a['comparison'] ?? null);
                default:
                    return ['error'=>'Инструмент не разрешён'];
            }
        } catch (UpstreamError $e) {
            $this->noteReadFailure($name);
            $this->failureMessage=$e->getMessage();
            return ['error'=>$e->getMessage(),'code'=>$e->reason];
        } catch (\InvalidArgumentException $e) {
            $this->noteReadFailure($name);
            return ['error'=>$e->getMessage()];
        } catch (\Throwable) {
            $this->noteReadFailure($name);
            return ['error'=>'Не удалось получить или проверить данные 1С. Не подменяй отсутствующие данные предположениями.'];
        }
    }

    private function readVirtual(string $source,array $fields,array $filters,string $start,string $end,int $limit,?\DateTimeImmutable $snapshot=null): array
    {
        if ($this->comparisonRequired) { $fields = self::comparisonFields($source,$fields); }
        $result = $this->odata->readVirtual($source,$fields,$filters,$start,$end,$limit,$snapshot);
        if ($source==='production_order_period' && $this->organizationFromOrder!==null) {
            $result['filters']['conditions'][]=['field'=>'Организация_Key','op'=>'eq','value'=>$this->organizationFromOrder['ref_key']];
        }
        $note = $this->odata->methodology($source,$result['period'],$filters,$fields);
        if ($source==='production_order_period') {
            $note=trim(($note??'').' Расход регистра не удостоверяет фактический выпуск или завершение заказа.');
        }
        if ($note !== null) {
            $result['methodology_note'] = $note;
            $this->methodologyNotes[$note] = true;
        }
        return $this->remember($result);
    }

    private static function comparisonFields(string $source,array $fields): array
    {
        if ($source==='sales_by_org' && in_array('СтоимостьTurnover',$fields,true)) {
            $fields = array_merge(['СтоимостьTurnover','НДСTurnover'],
                array_values(array_filter($fields,static fn($field)=>!in_array($field,['СтоимостьTurnover','НДСTurnover'],true))));
        }
        return $fields;
    }

    private function compareVirtual(array $args): array
    {
        $source = $this->arg($args,'source','string');
        $fields = $this->arg($args,'fields','array');
        $filters = $this->arg($args,'filters','array');
        $mode = $this->arg($args,'mode','string');
        if (!$this->comparisonRequired || !in_array($mode,['totals','rows'],true) || $fields === []
            || count($fields)>8 || array_filter($fields,'is_string') !== $fields
            || array_diff($fields,$this->odata->numericFields($source)) !== []) {
            throw new \InvalidArgumentException('Укажите числовые поля источника и режим сравнения.');
        }
        if ($mode==='totals' && array_diff($fields,$this->odata->moneyFields($source)) !== []) {
            throw new \InvalidArgumentException('Для этих показателей допустимо только сравнение сопоставимых строк.');
        }
        if (isset($args['organization_name'])) {
            $name = $this->arg($args,'organization_name','string');
            $found = $this->run('resolve_name',['source'=>'organizations','name'=>$name]);
            if (($found['status'] ?? '')!=='resolved') { return $found; }
            if (in_array('Организация_Key',array_column($filters,'field'),true)) {
                throw new \InvalidArgumentException('Задайте организацию одним отбором.');
            }
            $filters[] = ['field'=>'Организация_Key','op'=>'eq','value'=>$found['match']['ref_key']];
        }
        $periods = $this->requestedMonths ?? [
            ['first'=>$this->arg($args,'current_start','string'),'last'=>$this->arg($args,'current_end','string')],
            ['first'=>$this->arg($args,'previous_start','string'),'last'=>$this->arg($args,'previous_end','string')],
        ];
        $selected = $fields;
        $definition = $this->odata->describeVirtual()[$source];
        if ($mode==='rows') {
            foreach ($definition['dimensions'] as $dimension) {
                foreach ([$dimension.'_Key',$dimension,$dimension.'_Type'] as $candidate) {
                    if (isset($definition['fields'][$candidate])) { $selected[] = $candidate; }
                }
            }
            $selected = array_values(array_unique($selected));
        }
        $ids = [];
        foreach ($periods as $period) {
            $result = $this->readVirtual($source,$selected,$filters,$period['first'],$period['last'],$this->rowLimit());
            $ids[] = $result['table_id'];
        }
        return $this->compose($ids,['current_table_id'=>$ids[0],'previous_table_id'=>$ids[1],
            'mode'=>$mode,'fields'=>$fields]);
    }

    /** Store a selected table from the generic reader, without profile-specific enrichment. */
    public function rememberPublished(array $table):array
    {
        $id='table_'.(count($this->tables)+1);
        $this->tables[$id]=$table;
        $table['rows']=array_slice($table['rows'],0,8);
        return $table+['table_id'=>$id,'preview_only'=>count($table['rows'])<$table['row_count']];
    }

    public function localTable(string $id):?array { return $this->tables[$id]??null; }

    /** Explicit labels obtained through a published reference lookup; no implicit queries. */
    public function labelPublishedReferences(array $labels):void
    {
        foreach ($this->tables as &$table) {
            foreach ($table['rows'] as &$row) {
                foreach ($row as $field=>$value) {
                    if (is_string($value) && isset($labels[$value])) { $row[$field.'_Название']=$labels[$value]; }
                }
            }
            unset($row);
        }
        unset($table);
    }

    /** Mechanical grouping; no accounting or unit semantics are inferred by PHP. */
    public function processTable(array $a):array
    {
        $t=$this->localTable($a['table_id']);
        if ($t===null || $t['partial'] || $t['rows']===[]) {
            throw new \InvalidArgumentException('Нужна непустая полная таблица текущего запроса');
        }
        $by=$a['group_by']; $sum=$a['sum_fields']; $count=$a['count']??false;
        $fields=array_keys($t['rows'][0]); $units=$a['unit_fields']??[];
        if (array_diff([...$by,...$sum,...$units],$fields)!==[] || array_intersect($by,$sum)!==[]
            || array_diff($sum,$t['number_fields']??[])!==[] || array_diff($units,$by)!==[]
            || (!$count && $sum===[]) || ($sum!==[] && $units===[] && trim($a['unit']??'')==='')) {
            throw new \InvalidArgumentException('Укажи поля группировки, числовые поля и единицу/валюту либо поля единиц в группировке');
        }
        $groups=[];
        foreach ($t['rows'] as $row) {
            $key=[]; foreach ($by as $f) {
                if (!array_key_exists($f,$row) || $row[$f]===null) { throw new \InvalidArgumentException('Пустое поле группировки: '.$f); }
                $key[$f]=$row[$f];
            }
            $k=json_encode($key,JSON_THROW_ON_ERROR);
            $groups[$k]??=$key+array_fill_keys($sum,'0')+($count?['СтрокВГруппе'=>0]:[]);
            foreach ($by as $f) { if (isset($row[$f.'_Название'])) { $groups[$k][$f.'_Название']=$row[$f.'_Название']; } }
            foreach ($sum as $f) {
                $v=$row[$f]??null;
                if ((!is_string($v) && !is_int($v)) || !preg_match('/^-?[0-9]{1,24}(?:\.[0-9]{1,12})?$/D',(string)$v)) {
                    throw new \InvalidArgumentException('Несовместимый числовой формат: '.$f);
                }
                $groups[$k][$f]=bcadd($groups[$k][$f],(string)$v,12);
            }
            if ($count) { $groups[$k]['СтрокВГруппе']++; }
        }
        $rows=array_values($groups);
        $derived=array_replace($t,['rows'=>$rows,'row_count'=>count($rows),'partial'=>false,
            'number_fields'=>[...$sum,...($count?['СтрокВГруппе']:[])],
            'methodology_note'=>'Группировка по параметрам ИИ. Совместимость сумм: '.($a['unit']??implode(', ',$units)).'. Не новая методика учёта.']);
        unset($derived['total_row']);
        return $this->rememberPublished($derived);
    }

    private function remember(array $result): array
    {
        $this->readSucceeded = true;
        if ($result['source']!=='purchases_by_project_product') { $result = $this->odata->addReferenceLabels($result,false,$this->allowExport); }
        $result['number_fields'] ??= $this->odata->numericFields($result['source']);
        $result['currency'] = $this->odata->aggregationCurrency($result['source']);
        $id = 'table_' . (count($this->tables)+1);
        $this->tables[$id] = $result;
        $result['rows'] = array_slice($result['rows'],0,8);
        return $result + ['table_id'=>$id,'preview_only'=>count($result['rows']) < $result['row_count']];
    }

    private function noteReadFailure(string $tool): void
    {
        $this->failedTools[$tool] = true;
        if (in_array($tool,['read_rows','read_virtual','compare_virtual'],true)) { $this->failedRead = true; }
    }

    private function summarize(string $id, array $fields): array
    {
        $table = $this->tables[$id] ?? null;
        if ($table === null || $fields === [] || count($fields)>4) {
            throw new \InvalidArgumentException('Для итога нужна прочитанная таблица и список денежных полей');
        }
        if ($table['partial'] || $table['rows'] === []) {
            throw new \InvalidArgumentException('Итог не рассчитан: выборка неполная или данных нет');
        }
        $amounts=$this->sumMoney($table,$fields);
        $visible=Report::visibleFields($table);
        $labelField=array_key_first(array_diff_key($visible,array_flip($table['number_fields']??[])));
        $this->tables[$id]['total_row']=($labelField===null?[]:[$labelField=>'Итого'])+$amounts;
        $position=array_search($id,$this->reportTableIds,true);
        if ($position!==false && $this->report!==null) {
            $this->report['tables'][$position]=$this->tables[$id];
            if ($this->allowExport) { $this->attachment=$this->report; }
        }
        return $this->totals[$id] = ['currency'=>'RUB','amounts'=>$amounts];
    }

    private function sumMoney(array $table,array $fields): array
    {
        if ($this->odata->aggregationCurrency($table['source']) !== 'RUB') {
            throw new \InvalidArgumentException('Итог не рассчитан: единая валюта источника не подтверждена');
        }
        $amounts = [];
        foreach ($fields as $field) {
            if (!is_string($field) || !in_array($field,$this->odata->moneyFields($table['source']),true)) {
                throw new \InvalidArgumentException('Суммирование этого показателя не разрешено');
            }
            if ($table['rows'] === []) { continue; }
            $value = '0.000000';
            foreach ($table['rows'] as $row) {
                $number = $row[$field] ?? null;
                if ((!is_string($number) && !is_int($number))
                    || !preg_match('/^-?[0-9]{1,15}(?:\.[0-9]{1,6})?$/D',(string)$number)) {
                    throw new \InvalidArgumentException('Итог не рассчитан: значение отсутствует или формат несовместим');
                }
                $value = bcadd($value,(string)$number,6);
            }
            $amounts[$field] = rtrim(rtrim($value,'0'),'.');
        }
        return $amounts;
    }

    private function compose(array $ids,mixed $spec): array
    {
        if ($ids === [] || count($ids)>4) { throw new \InvalidArgumentException('Нужны от одной до четырёх прочитанных таблиц'); }
        $tables = [];
        foreach ($ids as $id) {
            if (!is_string($id) || !isset($this->tables[$id])) {
                throw new \InvalidArgumentException('Таблица не найдена в текущем запросе');
            }
            $tables[$id] = $this->tables[$id];
        }
        if ($this->comparisonRequired && $spec === null) {
            throw new \InvalidArgumentException('Нужно задать два периода для сравнения.');
        }
        $comparison = null;
        if ($spec !== null) {
            if (!is_array($spec)) { throw new \InvalidArgumentException('Некорректные параметры сравнения.'); }
            $idNow = $this->arg($spec,'current_table_id','string');
            $idThen = $this->arg($spec,'previous_table_id','string');
            $mode = $this->arg($spec,'mode','string');
            $fields = $this->arg($spec,'fields','array');
            if (!isset($tables[$idNow],$tables[$idThen]) || $idNow === $idThen || !in_array($mode,['totals','rows'],true) ||
                $fields === [] || count($fields)>8 || array_filter($fields,'is_string') !== $fields) {
                throw new \InvalidArgumentException('Укажите две разные таблицы и числовые поля сравнения.');
            }
            $a = $tables[$idNow]; $b = $tables[$idThen];
            $fields = self::comparisonFields($a['source'],$fields);
            if ($this->requestedMonths !== null) {
                foreach ([$a,$b] as $i=>$input) {
                    $period = Report::period($input);
                    $actual = ['first'=>$period['first'],'last'=>$period['last']];
                    if ($actual !== $this->requestedMonths[$i]) {
                        throw new \InvalidArgumentException('Даты таблицы не соответствуют полным месяцам, запрошенным для сравнения.');
                    }
                }
            }
            $totals = null;
            if ($mode==='totals' && !$a['partial'] && !$b['partial']) {
                $totals = [$this->sumMoney($a,$fields),$this->sumMoney($b,$fields)];
            }
            $comparison = Report::compare($a,$b,array_values(array_unique($fields)),$this->yearOverYear,$totals);
        }
        $orgs = [];
        $scopeLabels=[];
        $warnings = $comparison['warnings'] ?? [];
        foreach ($tables as $table) {
            $scopeLabel=$this->formatFilters(Report::filters($table));
            if ($scopeLabel!=='') { $scopeLabels[]=$scopeLabel; }
            if (isset($table['methodology_note'])) { $warnings[] = $table['methodology_note']; }
            if ($table['partial']) { $warnings[] = 'Хотя бы один источник вернул неполную выборку.'; }
            foreach (Report::filters($table) as $filter) {
                if (($filter['field'] ?? '') === 'Организация_Key' && is_string($filter['value'] ?? null)) {
                    $key = strtolower($filter['value']);
                    $name = $this->resolvedNames[$key] ?? null;
                    if ($name === null && !isset($table['published_read'])) {
                        try { $name = $this->odata->resolveRefs('organizations',[$key])[$key] ?? null; }
                        catch (\Exception) { /* Keep scope notice without exposing internal references. */ }
                    }
                    $orgs[] = $name ?? 'Выбранная организация';
                }
            }
        }
        $title = $comparison === null ? (count($tables)===1 ? Report::sourceName(reset($tables)['source']) : 'Отчёт УПП') :
            Report::sourceName($comparison['source']).' — сравнение периодов';
        $this->reportTableIds=array_keys($tables);
        $this->report = ['kind'=>'report','title'=>$title,'organization'=>$orgs===[] ? 'Отбор по организации не задан' :
            implode('; ',array_unique($orgs)),'tables'=>array_values($tables),'comparison'=>$comparison,
            'scope_labels'=>array_values(array_unique($scopeLabels)),'group_label'=>$this->groupLabel,
            'warnings'=>array_values(array_unique($warnings))];
        if ($this->allowExport) { $this->attachment = $this->report; }
        return ['status'=>'prepared','sections'=>count($tables),'comparison_rows'=>count($comparison['rows'] ?? []),
            'warnings'=>count($warnings),'attachment'=>$this->allowExport];
    }

    private static function textLine(string $value): string
    {
        return mb_substr(trim(preg_replace('/[\p{C}\s]+/u',' ',Report::publicText($value)) ?? ''),0,160);
    }

    private function formatFilters(array $filters): string
    {
        $parts = [];
        foreach (array_slice($filters,0,6) as $filter) {
            if (in_array($filter['field'] ?? '',['Date','Period','Active'],true)) { continue; }
            $value = $filter['value'] ?? null;
            if (!is_scalar($value)) { continue; }
            $value = $this->resolvedNames[strtolower((string)$value)] ?? $value;
            if (is_string($value) && preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/iD',$value)) {
                $value = 'выбранная ссылка 1С';
            }
            $ops = ['eq'=>'=','ne'=>'≠','gt'=>'>','ge'=>'≥','lt'=>'<','le'=>'≤'];
            $parts[] = Report::fieldName($filter['field']).' '.($ops[$filter['op']]??'').' '.self::textLine((string)$value);
        }
        return implode('; ',$parts);
    }

    public function answerFromEvidence(): array
    {
        if ($this->report !== null && $this->report['comparison'] !== null) {
            $lines = Report::comparisonText($this->report);
            return ['text'=>mb_substr(implode("\n",$lines),0,9500),'attachment'=>$this->attachment];
        }
        if ($this->comparisonRequired) {
            return ['text'=>'Сравнение не сформировано. Для расчёта нужны две сопоставимые выборки за запрошенные периоды.',
                'attachment'=>null];
        }
        $sections = [];
        $preview=$this->previewIds===null ? $this->tables : array_intersect_key($this->tables,array_fill_keys($this->previewIds,true));
        foreach (array_slice($preview,-3,null,true) as $id=>$table) {
            $lines = [Report::sourceName($table['source'])];
            $reportPeriod = Report::period($table);
            if ($reportPeriod['type']!=='none') { $lines[] = Report::periodLabel($reportPeriod).'.'; }
            $filters = $this->formatFilters(Report::filters($table));
            $lines[] = 'Отбор: '.($filters!==''?$filters:'без дополнительных отборов');
            if ($this->groupLabel!==null) { $lines[]='Разрез: '.$this->groupLabel.'.'; }
            if ($table['partial']) { $lines[] = 'Неполная выборка. Итог не рассчитан.'; }
            if ($table['rows'] === [] && !($table['confirmed_empty'] ?? false)) { $lines[] = '1С не вернула строк по этому отбору. Нулевой итог не подтверждён.'; }
            foreach ($this->totals[$id]['amounts'] ?? [] as $field=>$amount) {
                $lines[] = Report::fieldName($field).', итог: '.Report::number($amount,2).' руб.';
            }
            $displayRows=$table['display_rows'] ?? 4;
            foreach (array_slice($table['rows'],0,$displayRows) as $row) {
                $displayed = [];
                foreach ($row as $field=>$value) {
                    if ($value === null || $field==='Ref_Key' || isset($row[$field.'_Название'])
                        || str_ends_with($field,'_Key') || str_ends_with($field,'_Type') || Report::isGuid($value)) { continue; }
                    if (is_bool($value)) { $value = $value ? 'да' : 'нет'; }
                    $value = in_array($field,$table['number_fields'],true)
                        ? Report::number($value,Report::isMoney($field)?2:null) : self::textLine((string)$value);
                    $displayed[] = Report::fieldName($field).': '.$value;
                }
                if ($displayed !== []) { $lines[] = '• '.implode('; ',array_slice($displayed,0,8)); }
            }
            if ($table['row_count']>$displayRows) { $lines[] = 'В чате показано до четырёх строк. Для остальных запросите Excel или уточните отбор.'; }
            if (isset($table['methodology_note'])) { $lines[] = $table['methodology_note']; }
            $sections[] = implode("\n",$lines);
        }
        if ($sections === [] && $this->noDataAfterFailure()) {
            $sections[] = $this->failureMessage ?? 'Не удалось получить данные 1С для этого запроса. Уточните отбор или сократите период.';
        } elseif ($sections === [] && $this->resolvedNames !== [] && $this->failedTools === []) {
            $sections[] = 'Найдено в справочнике: '.implode('; ',array_map([self::class,'textLine'],
                array_slice(array_unique($this->resolvedNames),0,6))).'.';
            $sections[] = 'Данные отчёта не получены. Для отчёта укажите показатель и период.';
        } elseif ($sections === [] && $this->listedSources && $this->showSourceList && $this->failedTools === []) {
            $sections[] = 'Доступные источники: '.implode(', ',array_map([Report::class,'sourceName'],
                array_keys($this->odata->describe()+$this->odata->describeVirtual()))).'.';
            $sections[] = 'Укажите показатель, период и нужный отбор. Можно запросить Excel.';
        }
        if ($sections === []) { $sections[] = $this->failureMessage ?? 'Уточните, какие данные 1С нужны, за какой период и с каким отбором.'; }
        if ($this->failedTools !== [] && !$this->noDataAfterFailure()) {
            $sections[] = 'Часть операций не выполнена или отклонена. Ответ содержит только полученные данные 1С.';
            if ($this->failureMessage!==null && !in_array($this->failureMessage,$sections,true)) { $sections[]=$this->failureMessage; }
        }
        return ['text'=>mb_substr(implode("\n\n",$sections),0,9500),'attachment'=>$this->attachment];
    }
}

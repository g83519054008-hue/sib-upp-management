<?php
declare(strict_types=1);
namespace Sib\Management;

/** Builds report data without formulas or values supplied by the language model. */
final class Report
{
    private const SOURCE_NAMES = [
        'document_summary'=>'Итоги по документам',
        'organizations'=>'Организации','counterparties'=>'Контрагенты','products'=>'Номенклатура',
        'warehouses'=>'Склады','departments'=>'Подразделения','projects'=>'Проекты',
        'cash_articles'=>'Статьи движения денежных средств','production_statuses'=>'Статусы производства',
        'currencies'=>'Валюты','contracts'=>'Договоры','production_orders'=>'Документы производственных заказов',
        'customer_order_documents'=>'Документы заказов покупателей','supplier_order_documents'=>'Документы заказов поставщикам',
        'purchase_goods_rows'=>'Товары из поступления','purchase_services_rows'=>'Услуги из поступления',
        'sales_goods_rows'=>'Товары из реализации','sales_services_rows'=>'Услуги из реализации',
        'sales_by_org'=>'Продажи по организациям','sales_by_customer'=>'Продажи по покупателям',
        'sales_by_project'=>'Продажи по проектам','purchases_by_supplier'=>'Закупки по поставщикам',
        'purchases_by_project'=>'Закупки по проектам',
        'purchases_by_project_product'=>'Закупки по номенклатуре проекта',
        'purchases_by_org'=>'Закупки по организациям','management_summary'=>'Управленческие показатели',
        'sales_by_product'=>'Продажи по номенклатуре','sales_by_department'=>'Продажи по подразделениям',
        'customer_sales_rank'=>'Рейтинг покупателей по продажам','supplier_purchase_rank'=>'Рейтинг поставщиков по закупкам',
        'product_sales_rank'=>'Рейтинг товаров по продажам',
        'net_sales_by_org'=>'Продажи без НДС по организациям','net_sales_by_customer'=>'Продажи без НДС по покупателям',
        'net_sales_by_project'=>'Продажи без НДС по проектам',
        'net_sales_by_product'=>'Продажи без НДС по номенклатуре','net_sales_by_department'=>'Продажи без НДС по подразделениям',
        'cash_balance'=>'Остатки денежных средств','cash_flow'=>'Движение денежных средств',
        'cash_flow_incoming'=>'Поступления денег по статьям ДДС','cash_flow_outgoing'=>'Платежи по статьям ДДС',
        'cash_flow_by_project'=>'Фактическое движение денег по проектам',
        'payments_by_project'=>'Исходящие движения денег по проекту',
        'cash_flow_by_direction'=>'Денежный поток по направлениям',
        'cash_accounts'=>'Деньги по кассам и банковским счетам','cash_flow_summary'=>'Поступления, платежи и чистый поток',
        'settlements_by_contract'=>'Сальдо взаиморасчётов по договорам','warehouse_balance'=>'Физические остатки на складах',
        'settlements_period'=>'Взаиморасчёты за период по договорам',
        'settlements_organization_period'=>'Взаиморасчёты за период по организациям',
        'settlements_counterparty_period'=>'Взаиморасчёты за период по контрагентам',
        'settlement_movements'=>'Движения взаиморасчётов по документам',
        'settlement_documents'=>'Взаиморасчёты по документам расчётов',
        'warehouse_movement'=>'Движение и остатки товаров на складах',
        'stock_discrepancy'=>'Расхождение свободных остатков','stock_diff_free'=>'Расхождение свободных остатков',
        'warehouse_reserve'=>'Резерв товаров на складах',
        'free_stock'=>'Ресурсы регистра свободных остатков','customer_order_balance'=>'Остатки заказов покупателей',
        'customer_order_period'=>'Обороты и остатки заказов покупателей','supplier_order_period'=>'Обороты и остатки заказов поставщикам',
        'supplier_order_balance'=>'Остатки заказов поставщикам','production_order_balance'=>'Остатки производственных заказов',
        'production_order_period'=>'Движения и остатки производственных заказов',
        'production_receipt_comparison'=>'Количество заказа и прихода','production_receipt_documents'=>'Сменные отчёты с подтверждённым приходом',
        'shift_products_rows'=>'Продукция сменного отчёта','shift_materials_rows'=>'Материалы сменного отчёта',
        'accounting_ledger'=>'Бухгалтерская ОСВ','accounting_off_balance'=>'Забалансовые счета',
        'accounting_analytics'=>'Субконто по счёту','accounting_correspondence'=>'Обороты по корреспондирующим счетам',
        'accounting_postings'=>'Проводки по счёту',
        'accounting_expanded'=>'Развёрнутое сальдо по субсчетам',
        'accounting_matrix'=>'Обороты Дт и Кт',
    ];
    private const FIELD_NAMES = [
        'КоличествоДокументов'=>'Количество документов','СуммаДокументов'=>'Сумма документов',
        'Ref_Key'=>'Идентификатор записи','Description'=>'Наименование','Number'=>'Номер документа','Date'=>'Дата',
        'DeletionMark'=>'Пометка удаления','IsFolder'=>'Группа','Posted'=>'Проведён',
        'Owner_Key'=>'Владелец','Организация_Key'=>'Организация','Контрагент_Key'=>'Контрагент',
        'Проект_Key'=>'Проект','Подразделение_Key'=>'Подразделение','ДоговорКонтрагента_Key'=>'Договор',
        'Номенклатура_Key'=>'Товар','Склад_Key'=>'Склад','ВалютаДокумента_Key'=>'Валюта документа',
        'СкладОтправитель_Key'=>'Склад отправления','СкладПолучатель_Key'=>'Склад получения',
        'ВидДокумента'=>'Вид документа',
        'ДатаОтгрузки'=>'Плановая дата отгрузки','ДатаПоступления'=>'Плановая дата поступления',
        'ДатаОплаты'=>'Плановая дата оплаты','ДатаЗакрытияЗаказа'=>'Дата закрытия заказа',
        'НомерЗаказа'=>'Номер заказа','ДатаЗаказа'=>'Дата заказа',
        'НомерСтроки'=>'Номер строки','ЕдиницаИзмерения'=>'Единица измерения',
        'КоличествоПлан'=>'Количество по плану заказа',
        'ПериодПоказателя'=>'Период','ЗначениеПоказателя'=>'Значение',
        'ЗаказНаПроизводство_Key'=>'Производственный заказ','ХарактеристикаНоменклатуры_Key'=>'Характеристика',
        'БанковскийСчетКасса'=>'Касса или банковский счёт',
        'СуммаПоступлений'=>'Поступления','СуммаПлатежей'=>'Платежи','СуммаЧистогоПотока'=>'Чистый денежный поток',
        'ВалютаВзаиморасчетов_Key'=>'Валюта взаиморасчётов','ЕдиницаХраненияОстатков_Key'=>'Единица хранения',
        'ПервыйПериод'=>'Предыдущий период','ВторойПериод'=>'Текущий период',
        'СтоимостьTurnover'=>'Стоимость с НДС','СтоимостьБезСкидокTurnover'=>'Стоимость без скидок',
        'СтоимостьБезНДС'=>'Стоимость без НДС',
        'НДСTurnover'=>'НДС','СуммаЗакупок'=>'Сумма закупок','КоличествоTurnover'=>'Количество','СуммаУпрBalance'=>'Управленческая сумма остатка',
        'КоличествоOpeningBalance'=>'Начальное количество','КоличествоReceipt'=>'Приход количества','КоличествоExpense'=>'Расход количества',
        'КоличествоClosingBalance'=>'Конечное количество',
        'СуммаУпрTurnover'=>'Сумма оборота управленческого учёта','КоличествоBalance'=>'Количество остатка',
        'КоличествоСУчетомСерииBalance'=>'Количество с учётом серии','СуммаДокумента'=>'Сумма документа',
        'СуммаВключаетНДС'=>'Сумма включает НДС','ПриходРасход'=>'Приход / расход',
        'СуммаУпрOpeningBalance'=>'Начальное сальдо','СуммаУпрReceipt'=>'Приход',
        'СуммаУпрExpense'=>'Расход','СуммаУпрClosingBalance'=>'Конечное сальдо',
        'СуммаУпр'=>'Сумма движения в управленческой валюте','Period'=>'Дата движения',
        'ДокументВид'=>'Вид документа','ДокументДата'=>'Дата документа','ДокументНомер'=>'Номер документа',
        'СуммаВзаиморасчетовOpeningBalance'=>'Начальное сальдо в валюте расчётов',
        'СуммаВзаиморасчетовClosingBalance'=>'Конечное сальдо в валюте расчётов',
        'СуммаВзаиморасчетовReceipt'=>'Приход в валюте расчётов','СуммаВзаиморасчетовExpense'=>'Расход в валюте расчётов',
        'КодСчёта'=>'Код счёта','НазваниеСчёта'=>'Наименование счёта','РодительскийСчёт'=>'Родительский счёт',
        'Субконто1'=>'Субконто первого уровня','Субконто2'=>'Субконто второго уровня',
        'СчётДт'=>'Счёт дебета','СчётКт'=>'Счёт кредита','СубконтоДт'=>'Субконто дебета','СубконтоКт'=>'Субконто кредита',
        'ТекущееСальдо'=>'Сальдо после проводки',
        'ИтогоПоДт'=>'Итого по Дт',
        'СуммаOpeningBalanceDr'=>'Сальдо на начало · Дт','СуммаOpeningBalanceCr'=>'Сальдо на начало · Кт',
        'СуммаTurnoverDr'=>'Обороты · Дт','СуммаTurnoverCr'=>'Обороты · Кт',
        'СуммаClosingBalanceDr'=>'Сальдо на конец · Дт','СуммаClosingBalanceCr'=>'Сальдо на конец · Кт',
    ];

    public static function sourceName(string $source): string
    {
        return self::SOURCE_NAMES[$source] ?? (class_exists(DocumentCatalog::class) ? DocumentCatalog::title($source) : null) ?? 'Данные 1С';
    }

    public static function fieldName(string $field): string
    {
        if (in_array($field,['ВидНоменклатуры','ВидНоменклатуры_Key'],true)) { return 'Вид номенклатуры'; }
        if ($field==='КоличествоВБазовыхЕдиницах') { return 'Количество в базовых единицах'; }
        if ($field==='БазоваяЕдиница') { return 'Базовая единица'; }
        if ($field==='КатегорияЗакупок') { return 'Категория закупок'; }
        if (str_ends_with($field,'_Название')) { $field = mb_substr($field,0,-9,'UTF-8'); }
        if (isset(self::FIELD_NAMES[$field])) { return self::FIELD_NAMES[$field]; }
        $field = preg_replace('/_(?:Key|Type)$/D','',$field) ?? $field;
        $field = preg_replace_callback('/(OpeningBalance|ClosingBalance|Turnover|Receipt|Expense|Balance)$/D',
            static fn(array $m): string => ' ('.[
                'OpeningBalance'=>'начальный остаток','ClosingBalance'=>'конечный остаток',
                'Turnover'=>'оборот','Receipt'=>'приход','Expense'=>'расход','Balance'=>'остаток',
            ][$m[1]].')',$field) ?? $field;
        $field = preg_replace('/(?<=[а-яёa-z0-9])(?=[А-ЯЁA-Z])/u',' ',$field) ?? $field;
        return str_replace('_',' ',$field);
    }

    public static function period(array $table): array
    {
        $period = $table['period'] ?? [];
        if (isset($period['as_of_moment'])) {
            $moment=$period['as_of_moment'];
            return ['text'=>'На '.str_replace('T',' ',$moment),'type'=>'balance','first'=>$moment,'last'=>$moment];
        }
        if (isset($period['as_of_start_of_day'])) {
            return ['text'=>'На начало '.$period['as_of_start_of_day'],'type'=>'balance',
                'first'=>$period['as_of_start_of_day'],'last'=>$period['as_of_start_of_day']];
        }
        if (isset($period['start'],$period['end_inclusive'])) {
            return ['text'=>$period['start'].' — '.$period['end_inclusive'].' включительно','type'=>'interval',
                'first'=>$period['start'],'last'=>$period['end_inclusive']];
        }
        $bounds = [];
        foreach ($table['filters'] ?? [] as $f) {
            if (in_array($f['field'] ?? '',['Date','Period',$table['date_field'] ?? 'Date'],true) && in_array($f['op'] ?? '',['ge','le','lt'],true)
                && is_string($f['value'] ?? null)) { $bounds[$f['op']] = $f['value']; }
        }
        if (isset($bounds['ge']) && (isset($bounds['le']) || isset($bounds['lt']))) {
            $first = $bounds['ge']; $last = $bounds['le'] ?? $bounds['lt'];
            return ['text'=>$first.' — '.$last.(isset($bounds['le'])?' включительно':' (верхняя граница не включена)'),
                'type'=>'documents','first'=>$first,'last'=>$last];
        }
        return ['text'=>'Не задан','type'=>'none','first'=>'','last'=>''];
    }

    public static function verifyPeriods(array $current,array $previous,bool $yearOverYear): array
    {
        $now = self::period($current); $then = self::period($previous);
        if ($now['type'] === 'none' || $now['type'] !== $then['type'] || $then['last'] >= $now['first']) {
            throw new \InvalidArgumentException('Для сравнения нужны два непересекающихся периода одного вида: предыдущий и текущий.');
        }
        if ($yearOverYear) {
            $a = new \DateTimeImmutable($now['first']); $b = new \DateTimeImmutable($then['first']);
            $lastA = new \DateTimeImmutable($now['last']); $lastB = new \DateTimeImmutable($then['last']);
            if ($a->format('m-d') !== $b->format('m-d') || (int)$a->format('Y')-(int)$b->format('Y') !== 1 ||
                ($lastA->format('m-d') !== $lastB->format('m-d') &&
                    !($lastA->format('m') === $lastB->format('m') && $lastA->format('d')===$lastA->format('t') &&
                        $lastB->format('d')===$lastB->format('t')))) {
                throw new \InvalidArgumentException('Для сравнения год к году нужны одинаковые календарные границы с поправкой на високосный февраль.');
            }
        }
        return [$now,$then];
    }

    public static function filters(array $table): array
    {
        $out = [];
        foreach ($table['filters']['conditions'] ?? $table['filters'] ?? [] as $filter) {
            if (!in_array($filter['field'] ?? '',['Date','Period'],true)) { $out[] = $filter; }
        }
        usort($out,static fn($a,$b)=>strcmp(json_encode($a),json_encode($b)));
        return $out;
    }

    private static function decimal(mixed $value): ?string
    {
        if ((!is_string($value) && !is_int($value))
            || !preg_match('/^-?[0-9]{1,15}(?:\.[0-9]{1,6})?$/D',(string)$value)) { return null; }
        return (string)$value;
    }

    public static function delta(mixed $current,mixed $previous): array
    {
        $a = self::decimal($current); $b = self::decimal($previous);
        if ($a === null || $b === null) { return ['current'=>$a,'previous'=>$b,'change'=>null,'ratio'=>null]; }
        $change = bcsub($a,$b,6);
        return ['current'=>$a,'previous'=>$b,'change'=>$change,
            'ratio'=>bccomp($b,'0',6)===0 ? null : bcdiv($change,ltrim($b,'-'),8)];
    }

    public static function isMoney(string $field): bool
    {
        return in_array($field,['ЗначениеПоказателя','Цена'],true)
            || preg_match('/Сумма|Стоимость|НДС.*(?:Balance|Turnover|Receipt|Expense)|^НДС$|^Кт |^ИтогоПоДт$/u',$field) === 1;
    }

    public static function publicText(string $text): string
    {
        return preg_replace('/[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}/i','[скрыто]',$text) ?? '';
    }

    public static function number(mixed $value,?int $places=null): string
    {
        if ((!is_int($value) && !is_string($value)) || !preg_match('/^-?[0-9]+(?:\.[0-9]+)?$/D',(string)$value)) {
            return 'нет данных';
        }
        $value = (string)$value;
        if ($places !== null) {
            $half = '0.'.str_repeat('0',$places).'5';
            $value = bcadd($value,str_starts_with($value,'-') ? '-'.$half : $half,$places);
        }
        $negative = str_starts_with($value,'-');
        [$whole,$fraction] = array_pad(explode('.',ltrim($value,'-'),2),2,'');
        if ($places === null) { $fraction = rtrim($fraction,'0'); }
        $grouped = preg_replace('/\B(?=(?:[0-9]{3})+(?![0-9]))/',' ',$whole) ?? $whole;
        return ($negative && trim($whole.$fraction,'0')!=='' ? '−' : '').$grouped.($fraction==='' ? '' : ','.$fraction);
    }

    public static function percent(array $row): string
    {
        $percent = bcdiv(bcmul($row['change'],'100',6),ltrim($row['previous'],'-'),24);
        return self::number($percent,1).'%';
    }

    public static function periodLabel(array $period): string
    {
        if ($period['type'] === 'interval') {
            $start = new \DateTimeImmutable($period['first']);
            if ($start->format('d')==='01' && $start->format('Y-m-t')===$period['last']) {
                $months = ['Январь','Февраль','Март','Апрель','Май','Июнь','Июль','Август','Сентябрь','Октябрь','Ноябрь','Декабрь'];
                return $months[(int)$start->format('n')-1].' '.$start->format('Y');
            }
        }
        return $period['text'];
    }

    public static function comparisonText(array $report): array
    {
        $comparison = $report['comparison'];
        $rows = $comparison['rows'];
        $first = $rows[0] ?? [];
        $vat = $rows[1] ?? [];
        $sales = $comparison['source']==='sales_by_org' && ($first['field'] ?? '')==='СтоимостьTurnover'
            && ($first['name'] ?? '')==='Итого';
        $organization = self::publicText($report['organization']);
        $title = $sales ? 'Продажи'.($organization==='Отбор по организации не задан' ? '' : ' «'.$organization.'»').' с НДС'
            : $report['title'].' — '.$organization;
        $lines = [$title.':',''];
        foreach ($report['scope_labels'] ?? [] as $scope) { $lines[]='Отбор: '.$scope.'.'; }
        if (isset($report['group_label'])) { $lines[]='Разрез: '.$report['group_label'].'.'; }
        $format = static fn(mixed $value): string => self::number($value,2);
        if ($sales) {
            $showVat = ($vat['field'] ?? '')==='НДСTurnover' && $vat['name']==='Итого';
            foreach (['current','previous'] as $period) {
                $lines[] = $comparison[$period.'_label'].': '.$format($first[$period])
                    .($showVat ? '; НДС — '.$format($vat[$period]) : '').'.';
            }
            $lines[] = 'Изменение: '.$format($first['change']).self::dynamicNote($first).'.';
            $rows = array_slice($rows,$showVat ? 2 : 1);
        } else {
            $lines[] = $comparison['current_label'].' / '.$comparison['previous_label'].'.';
        }
        foreach (array_slice($rows,0,12) as $row) {
            $places = self::isMoney($row['field']) ? 2 : null;
            $label = ($row['name']==='Итого' ? '' : self::publicText($row['name']).' · ').$row['metric'];
            $lines[] = $label.($row['unit']===null ? '' : ' ('.$row['unit'].')').': '
                .self::number($row['current'],$places).' / '.self::number($row['previous'],$places)
                .'; изменение '.self::number($row['change'],$places).self::dynamicNote($row).'.';
        }
        if (count($rows)>12) { $lines[] = 'В чате показано до 12 дополнительных строк. Остальные доступны в Excel.'; }
        return array_merge($lines,$report['warnings']);
    }

    private static function dynamicNote(array $row): string
    {
        if ($row['ratio']!==null) { return ' ('.self::percent($row).')'; }
        return $row['change']!==null ? ' (процент не рассчитан при нулевой базе)' : '';
    }

    private static function indexedRows(array $table,array $fields): array
    {
        $keys = [];
        foreach ($table['dimensions'] ?? [] as $dim) {
            $withKey = $dim.'_Key';
            $keys[] = array_key_exists($withKey,$table['rows'][0] ?? []) ? $withKey : $dim;
        }
        if ($keys === []) { $keys = ['Ref_Key']; }
        $indexed = [];
        foreach ($table['rows'] as $row) {
            $identity = []; $labels = [];
            foreach ($keys as $key) {
                if (!array_key_exists($key,$row)) {
                    throw new \InvalidArgumentException('Для сравнения строк запросите поля всех разрезов обеих таблиц.');
                }
                $identity[] = [$row[$key],$row[$key.'_Type'] ?? null];
                $label = $row[$key.'_Название'] ?? (self::isGuid($row[$key]) ? null : $row[$key]);
                if (is_scalar($label) && (string)$label !== '') { $labels[] = self::fieldName($key).': '.$label; }
            }
            $id = json_encode($identity,JSON_THROW_ON_ERROR);
            if (isset($indexed[$id])) { throw new \InvalidArgumentException('Повторяющийся разрез. Сравнение строк не рассчитано.'); }
            $indexed[$id] = ['name'=>$labels === [] ? 'Разрез без наименования' : implode('; ',$labels),
                'values'=>array_intersect_key($row,array_fill_keys($fields,true)),
                'currency'=>$table['currency'] ?? ($row['ВалютаДокумента_Key'] ?? $row['ВалютаВзаиморасчетов_Key'] ?? null),
                'unit'=>$row['ЕдиницаХранения_Название'] ?? $row['ЕдиницаХраненияОстатков_Key_Название'] ?? null,
                'metric'=>$row[$table['metric_dimension'] ?? ''] ?? null];
        }
        return $indexed;
    }

    public static function compare(array $current,array $previous,array $fields,bool $yearOverYear,?array $totals = null): array
    {
        if ($current['source'] !== $previous['source'] || self::filters($current) !== self::filters($previous)
            || ($current['dimensions'] ?? []) !== ($previous['dimensions'] ?? [])
            || ($current['metric_dimension'] ?? null)!==($previous['metric_dimension'] ?? null)) {
            throw new \InvalidArgumentException('Источники, разрезы и отборы сравниваемых таблиц должны совпадать.');
        }
        if ($fields === [] || count($fields)>8 || array_diff($fields,$current['number_fields'] ?? []) !== []
            || array_diff($fields,$previous['number_fields'] ?? []) !== []) {
            throw new \InvalidArgumentException('Укажите числовые поля, выбранные в обоих периодах.');
        }
        [$now,$then] = self::verifyPeriods($current,$previous,$yearOverYear);
        $comparison = ['source'=>$current['source'],'current_period'=>$now['text'],'previous_period'=>$then['text'],
            'current_label'=>self::periodLabel($now),'previous_label'=>self::periodLabel($then),
            'currency'=>$current['currency'] ?? null,'rows'=>[],'warnings'=>[]];
        if ($current['partial'] || $previous['partial']) {
            $comparison['warnings'][] = 'Хотя бы один период получен частично. Изменения и итоги не рассчитаны.';
            return $comparison;
        }
        if ($totals !== null) {
            $indexed = ['all'=>['name'=>'Итого','values'=>$totals[0],'currency'=>$current['currency'] ?? null]];
            $baseline = ['all'=>['name'=>'Итого','values'=>$totals[1],'currency'=>$previous['currency'] ?? null]];
        } else {
            $indexed = self::indexedRows($current,$fields);
            $baseline = self::indexedRows($previous,$fields);
        }
        if ($current['rows'] === [] || $previous['rows'] === []) {
            $comparison['warnings'][] = 'В одном из периодов нет строк. Отсутствие данных не заменено нулём.';
        }
        foreach (array_keys($indexed+$baseline) as $key) {
            $a = $indexed[$key] ?? [];
            $b = $baseline[$key] ?? [];
            foreach ($fields as $field) {
                $isQuantity = str_starts_with($field,'Количество');
                $type = $isQuantity ? 'unit' : 'currency';
                $basis = $a[$type] ?? $b[$type] ?? null;
                $values = self::delta($a['values'][$field] ?? null,$b['values'][$field] ?? null);
                if ($a !== [] && $b !== [] && ($basis === null || $basis !== ($b[$type] ?? null))) {
                    $values['change'] = $values['ratio'] = null;
                    $comparison['warnings'][] = 'Для части строк единая валюта или единица измерения не подтверждена. Изменение не рассчитано.';
                }
                $metric=$a['metric'] ?? $b['metric'] ?? null;
                $comparison['rows'][] = ['name'=>$metric===null?($a['name'] ?? $b['name']):'Итого',
                    'field'=>$field,'metric'=>$metric ?? self::fieldName($field),
                    'unit'=>$basis==='RUB'?'руб.':(is_string($basis) && !self::isGuid($basis)?$basis:null)]+$values;
            }
        }
        $comparison['warnings'] = array_values(array_unique($comparison['warnings']));
        return $comparison;
    }

    /** Both directions must be observed before the net can be computed. */
    public static function cashTotals(?string $incoming,?string $outgoing): array
    {
        $payments=$outgoing===null?null:ltrim($outgoing,'-');
        return ['СуммаПоступлений'=>$incoming,'СуммаПлатежей'=>$payments,
            'СуммаЧистогоПотока'=>$incoming!==null && $payments!==null?bcsub($incoming,$payments,6):null];
    }

    public static function isGuid(mixed $value): bool
    {
        return is_string($value) && (bool)preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/iD',$value);
    }

    public static function visibleFields(array $table): array
    {
        $fields = [];
        foreach ($table['rows'] as $row) {
            foreach ($row as $field=>$value) {
                if ($field==='Ref_Key' || isset($row[$field.'_Название']) || str_ends_with($field,'_Key') || str_ends_with($field,'_Type')
                    || self::isGuid($value)) { continue; }
                $fields[$field] = self::fieldName($field);
            }
        }
        return $fields;
    }
}

<?php
declare(strict_types=1);
namespace Sib\Management;

/** A scoped summary of accepted register resources, with each component checked independently. */
final class ManagementSummary
{
    public const MEASURES=[
        'sales_by_org'=>['СтоимостьTurnover'=>'Продажи с НДС'],
        'purchases_by_org'=>['СтоимостьTurnover'=>'Закупки с НДС','НДСTurnover'=>'НДС по закупкам'],
        'cash_balance'=>['СуммаУпрBalance'=>'Остаток денег'],
        'cash_flow_by_direction'=>['incoming'=>'Поступления денег','outgoing'=>'Платежи','net'=>'Чистый денежный поток'],
        'settlements_organization_period'=>['СуммаУпрClosingBalance'=>'Свёрнутое сальдо взаиморасчётов'],
    ];

    public function __construct(private OData $odata,private Tools $tools) {}

    public function answer(array $request,callable $guard): array
    {
        $reply=static fn(string $text,string $kind='clarification',?array $attachment=null): array=>
            ['text'=>$text,'attachment'=>$attachment,'report_state'=>$request,'context_kind'=>$kind];
        if (array_keys($request['scopes'])!==['organizations'] || $request['period']===null
            || $request['as_of'] || $request['detail']!==null
            || $request['metric']!==null || $request['limit']!==null || isset($request['rank_limit'])) {
            return $reply('Для управленческой сводки укажите одну организацию и период. Дополнительные разрезы доступны в отдельных отчётах.');
        }
        $previous=$request['previous'];
        foreach (array_filter([$request['period'],$previous]) as [$start,$end]) {
            if ((new \DateTimeImmutable($start))->diff(new \DateTimeImmutable($end))->days>365) {
                return $reply('Для сводки укажите периоды до 366 дней каждый.');
            }
        }
        if (($request['compare_requested']??false) && $previous===null) {
            return $reply('Укажите предыдущий период для сравнения.');
        }
        if ($previous!==null) {
            try {
                Report::verifyPeriods(self::table($request['period'],[]),self::table($previous,[]),false);
            } catch (\InvalidArgumentException $error) {
                return $reply($error->getMessage());
            }
        }
        $guard();
        $org=$this->tools->run('resolve_name',['source'=>'organizations','name'=>$request['scopes']['organizations']]);
        if (($org['status']??null)!=='resolved') {
            return $reply($this->tools->clarification()??$org['error']??'Уточните наименование организации.');
        }
        $company=$org['match']['ref_key'];
        $organization=Report::publicText($org['match']['name']);
        $this->odata->requireReportScope(['Организация_Key'=>$company]);
        $current=self::table($request['period'],$this->rows($request['period'],$company,$guard));
        $report=['kind'=>'report','title'=>'Управленческая сводка','organization'=>$organization,
            'scope_labels'=>['Организация — '.$organization],'tables'=>[$current],'comparison'=>null,
            'warnings'=>['Суммы в управленческих рублях. ДДС включает внутренние переводы. Раздельные долг, авансы, просрочка, исполнение заказов и проектные итоги в сводку пока не входят.']];
        if ($previous!==null) {
            $baseline=self::table($previous,$this->rows($previous,$company,$guard));
            $report['tables'][]=$baseline;
            $report['comparison']=Report::compare($current,$baseline,['ЗначениеПоказателя'],false);
            foreach ($report['tables'] as $table) {
                foreach ($table['rows'] as $row) {
                    if ($row['Примечание']!=='') {
                        $report['warnings'][]=$row['ЗначениеПоказателя']===null
                            ? $row['Показатель'].' ('.$row['ПериодПоказателя'].') — '.$row['Примечание']
                            : $row['Примечание'];
                    }
                }
            }
            $report['warnings']=array_values(array_unique($report['warnings']));
            return $reply(implode("\n",Report::comparisonText($report)),'report',$request['excel']?$report:null);
        }
        $text=[$report['title'],$organization,Report::period($current)['text']];
        foreach ($current['rows'] as $row) {
            $value=$row['ЗначениеПоказателя'];
            $text[]=$row['Показатель'].' — '.($value===null?$row['Примечание']:Report::number($value,2).' руб.');
            if ($value!==null && $row['Примечание']!=='') { $report['warnings'][]=$row['Примечание']; }
        }
        $report['warnings']=array_values(array_unique($report['warnings']));
        return $reply(implode("\n",[...$text,...$report['warnings']]),'report',$request['excel']?$report:null);
    }

    private function rows(array $period,string $company,callable $guard): array
    {
        $filter=[['field'=>'Организация_Key','op'=>'eq','value'=>$company]];
        [$start,$end]=$period;
        $next=(new \DateTimeImmutable($end))->modify('+1 day')->format('Y-m-d');
        $interval=['start'=>$start,'end_inclusive'=>$end];
        $periodText=Report::period(['period'=>$interval])['text'];
        $endText='На конец '.$end;
        $read=function(string $source,array $fields,bool $snapshot=false) use ($guard,$company,$filter,$start,$end,$next): array {
            $guard();
            if ($this->odata->aggregationCurrency($source)!=='RUB') { return [[], 'Валюта показателя не подтверждена.']; }
            $fields=['Организация_Key',...$fields];
            try {
                $data=$this->odata->readVirtual($source,$fields,$filter,$snapshot?'':$start,$snapshot?$next:$end,3);
            } catch (UpstreamError | \InvalidArgumentException $error) {
                return [[],$error->getMessage()];
            }
            if ($data['partial']) { return [[], 'Полнота выборки не подтверждена.']; }
            $rows=$data['rows']??[];
            if ($rows===[]) { return [[], '1С не вернула строк по этому показателю.']; }
            foreach ($rows as $row) {
                if (($row['Организация_Key']??null)!==$company) { return [[], '1С вернула строку другой организации.']; }
            }
            return [$rows,$this->odata->methodology($source,$data['period'],$filter,$fields)??''];
        };
        $rows=[];
        $put=static function(string $metric,string $when,?string $value,string $note='') use (&$rows):void {
            $rows[]=['Показатель'=>$metric,'ПериодПоказателя'=>$when,'ЗначениеПоказателя'=>$value,'ЕдиницаИзмерения'=>'руб.',
                'Примечание'=>$note!==''?$note:($value===null?'1С не вернула подтверждённое значение.':'')];
        };
        $single=static function(string $source,array $measures,string $when,bool $snapshot=false) use ($put,$read):void {
            [$items,$note]=$read($source,array_keys($measures),$snapshot);
            foreach ($measures as $field=>$label) {
                $value=count($items)===1?self::decimal($items[0][$field]??null):null;
                $put($label,$when,$value,$value===null && $items!==[]?'1С не вернула единственный числовой итог.':$note);
            }
        };
        $single('sales_by_org',self::MEASURES['sales_by_org'],$periodText);
        $single('purchases_by_org',self::MEASURES['purchases_by_org'],$periodText);
        $single('cash_balance',self::MEASURES['cash_balance'],$endText,true);
        [$flow,$note]=$read('cash_flow_by_direction',['ПриходРасход','СуммаУпрTurnover']);
        $flowAmounts=[];
        foreach ($flow as $row) {
            $direction=mb_strtolower((string)($row['ПриходРасход']??''));
            $amount=self::decimal($row['СуммаУпрTurnover']??null);
            if (!preg_match('/(?:^|\.)(приход|расход)$/u',$direction,$match) || $amount===null || isset($flowAmounts[$match[1]])) {
                $flowAmounts=[];
                $note='1С не вернула однозначные итоги по направлениям денежного потока.';
                break;
            }
            $flowAmounts[$match[1]]=$amount;
        }
        $totals=Report::cashTotals($flowAmounts['приход']??null,$flowAmounts['расход']??null);
        $incoming=$totals['СуммаПоступлений'];
        $outgoing=$totals['СуммаПлатежей'];
        $net=$totals['СуммаЧистогоПотока'];
        $labels=self::MEASURES['cash_flow_by_direction'];
        $put($labels['incoming'],$periodText,$incoming,$incoming===null && $flowAmounts!==[]?'Нет строки прихода.':$note);
        $put($labels['outgoing'],$periodText,$outgoing,$outgoing===null && $flowAmounts!==[]?'Нет строки расхода.':$note);
        $put($labels['net'],$periodText,$net,$net===null && $flowAmounts!==[]?'Нужны оба направления движения денег.':$note);
        $single('settlements_organization_period',self::MEASURES['settlements_organization_period'],$endText);
        return $rows;
    }

    private static function table(array $period,array $rows): array
    {
        return ['source'=>'management_summary','rows'=>$rows,'number_fields'=>['ЗначениеПоказателя'],
            'dimensions'=>['Показатель'],'metric_dimension'=>'Показатель',
            'period'=>['start'=>$period[0],'end_inclusive'=>$period[1]],'partial'=>false,'currency'=>'RUB'];
    }

    private static function decimal(mixed $value): ?string
    {
        return (is_string($value)||is_int($value)) && preg_match('/^-?\d{1,15}(?:\.\d{1,6})?$/D',(string)$value)?(string)$value:null;
    }
}

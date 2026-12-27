<?php
declare(strict_types=1);
namespace Sib\Management;

/** Trial balance in the accounting currency. Monetary resources come from the accounting register only. */
final class AccountingLedger
{
    private const NO_PARENT='00000000-0000-0000-0000-000000000000';
    private const ANALYTICS_TYPES=[
        'bank_accounts'=>'StandardODATA.Catalog_БанковскиеСчета',
        'cash_articles'=>'StandardODATA.Catalog_СтатьиДвиженияДенежныхСредств',
        'counterparties'=>'StandardODATA.Catalog_Контрагенты',
        'contracts'=>'StandardODATA.Catalog_ДоговорыКонтрагентов',
    ];
    private const SETTLEMENT_ACCOUNTS=[
        '60'=>['60.01'=>['Расчёты с поставщиками','поставщик',null],
            '60.02'=>['Выданные авансы','аванс','выдан']],
        '62'=>['62.01'=>['Расчёты с покупателями','покупател',null],
            '62.02'=>['Полученные авансы','аванс','полученн']],
    ];
    public const AMOUNTS=[
        'СуммаOpeningBalanceDr','СуммаOpeningBalanceCr','СуммаTurnoverDr',
        'СуммаTurnoverCr','СуммаClosingBalanceDr','СуммаClosingBalanceCr',
    ];
    public const EXPANDED_AMOUNTS=[
        'СуммаOpeningBalanceDr'=>'СуммаOpeningSplittedBalanceDr','СуммаOpeningBalanceCr'=>'СуммаOpeningSplittedBalanceCr',
        'СуммаClosingBalanceDr'=>'СуммаClosingSplittedBalanceDr','СуммаClosingBalanceCr'=>'СуммаClosingSplittedBalanceCr',
    ];

    public function __construct(private OData $odata) {}

    public function byAccount(string $organization,array $period,array $accounts,bool $offBalance=false): array
    {
        if ($accounts===[]) { throw new \InvalidArgumentException('Укажите подтверждённый код бухгалтерского счёта.'); }
        $rows=$this->odata->readAccountingLedger($organization,$period[0],$period[1],$accounts);
        return self::accountSummary($rows,count($accounts)>1,$offBalance);
    }

    private static function accountSummary(array $rows,bool $rollUp,bool $offBalance): array
    {
        $totals=$rows===[]?null:self::totals($rows);
        return [
            'totals'=>$totals===null || $offBalance?$totals:self::netBalances($totals,$rollUp),
            'rows'=>count($rows),
        ];
    }

    public function settlementAccounts(string $organization,array $period,array $subledger,callable $guard): array
    {
        $chart=$this->odata->accountingChart();
        $typed=self::subledgerKeys($subledger);
        $groups=[];
        foreach (self::SETTLEMENT_ACCOUNTS as $parentCode=>$codes) {
            foreach ($codes as $code=>[$label,$first,$second]) {
                [$node,$refs]=self::accountScope($chart,$code);
                $description=mb_strtolower($node['Description']);
                if ($node['OffBalance'] || count($refs)!==1 || ($chart[$node['Parent_Key']]['Code']??null)!==(string)$parentCode
                    || !str_contains($description,$first) || ($second!==null && !str_contains($description,$second))) {
                    throw new \InvalidArgumentException('Назначение расчётного субсчёта '.$code.' не подтверждено в плане счетов.');
                }
                $groups[$parentCode][$refs[0]]=[$code,$label];
            }
        }
        $accounts=[];
        $count=0;
        foreach ($groups as $refs) {
            $guard();
            $data=$this->odata->readAccountingLedger($organization,$period[0],$period[1],array_keys($refs),false,$typed);
            $count+=count($data);
            $byAccount=[];
            foreach ($data as $row) { $byAccount[$row['Account_Key']][]=$row; }
            foreach ($refs as $ref=>[$code,$label]) {
                $values=self::accountSummary($byAccount[$ref]??[],false,false)['totals'];
                $accounts[]=['КодСчёта'=>$code,'НазваниеСчёта'=>$label,'Примечание'=>$values===null?'1С не вернула строк':'']
                    +($values??array_fill_keys(self::AMOUNTS,null));
            }
        }
        return ['settlement_accounts'=>$accounts,'subledger'=>$subledger,'rows'=>$count];
    }

    public function byCode(string $organization,array $period,string $code,array $axes=[],bool $expanded=false,array $subledger=[]): array
    {
        $chart=$this->odata->accountingChart();
        [$parent,$accounts]=self::accountScope($chart,$code);
        if ($expanded && ($parent['Code']!=='60' || $parent['OffBalance'])) {
            throw new \InvalidArgumentException('Развёрнутый итог сверён со штатной ОСВ только для счёта 60.');
        }
        $rows=$this->odata->readAccountingLedger($organization,$period[0],$period[1],$accounts,$expanded,self::subledgerKeys($subledger));
        $summary=self::accountSummary($rows,count($accounts)>1,$parent['OffBalance'])
            +['account'=>$parent['Code'],'name'=>$parent['Description'],'off_balance'=>$parent['OffBalance'],
                'subledger'=>$subledger];
        if ($expanded && $rows!==[]) {
            $summary['expanded_totals']=self::totals($rows,true);
            $byAccount=[];
            foreach ($rows as $row) { $byAccount[$row['Account_Key']][]=$row; }
            foreach ($byAccount as $key=>$group) {
                $summary['expanded_accounts'][]=['КодСчёта'=>$chart[$key]['Code'],
                    'НазваниеСчёта'=>Report::publicText($chart[$key]['Description'])]+self::totals($group,true);
            }
        }
        if ($axes!==[] && $rows!==[]) {
            $summary['analytics']=$this->analytics($rows,$chart,$axes,$parent['OffBalance'],$expanded);
        }
        return $summary;
    }

    private static function subledgerKeys(array $subledger): array
    {
        $required=[];
        foreach ($subledger as $catalog=>$selection) {
            $key=$selection['ref_key']??null;
            if (!isset(self::ANALYTICS_TYPES[$catalog]) || !Report::isGuid($key) || $key===self::NO_PARENT) {
                throw new \InvalidArgumentException('Не удалось подтвердить обязательное субконто.');
            }
            $required[self::ANALYTICS_TYPES[$catalog]]=strtolower($key);
        }
        return $required;
    }

    public static function matchesSubledger(array $row,array $required,string $side,array &$observed=[]): bool
    {
        if ($required===[]) { return true; }
        $present=[];
        for ($i=1;$i<=3;$i++) {
            $field='ExtDimension'.$side.$i;
            $type=$row[$field.'_Type'];
            if (!is_string($type) || !isset($required[$type])) { continue; }
            $key=$row[$field];
            if (!Report::isGuid($key)) { throw new UpstreamError('response','1С'); }
            $observed[$type]=true;
            if ($required[$type]===strtolower($key)) { $present[$type]=true; }
        }
        return count($present)===count($required);
    }

    private static function requireObservedSubledger(array $required,array $observed): void
    {
        if (array_diff_key($required,$observed)!==[]) {
            throw new \InvalidArgumentException('По выбранному счёту 1С не вернула подтверждённый разрез запрошенного субконто.');
        }
    }

    private static function accountScope(array $chart,string $code): array
    {
        $matches=array_filter($chart,static fn(array $account): bool=>mb_strtoupper($account['Code'])===mb_strtoupper($code));
        if (count($matches)!==1) {
            throw new \InvalidArgumentException('Уточните точный код счёта или субсчёта из плана счетов.');
        }
        $key=array_key_first($matches);
        $parent=$chart[$key];
        $accounts=[$key];
        for ($i=0;$i<count($accounts);$i++) {
            foreach ($chart as $ref=>$candidate) {
                if ($candidate['Parent_Key']!==$accounts[$i]) { continue; }
                if (in_array($ref,$accounts,true) || $parent['OffBalance']!==$candidate['OffBalance']) {
                    throw new \InvalidArgumentException('ОСВ не рассчитана. Не удалось подтвердить иерархию счёта.');
                }
                $accounts[]=$ref;
            }
        }
        return [$parent,$accounts];
    }

    public function matrix(string $organization,array $period,array $accounts,array $subledger,callable $guard): array
    {
        $chart=$this->odata->accountingChart();
        $scope=[];
        $labels=[];
        foreach ($accounts as $side=>$code) {
            if (!in_array($side,['Dr','Cr','either'],true)) { throw new \InvalidArgumentException('Уточните сторону счёта.'); }
            [$account,$scope[$side]]=self::accountScope($chart,$code);
            $labels[]=['Dr'=>'Дебет','Cr'=>'Кредит','either'=>'Счёт в дебете или кредите'][$side].' — '.$account['Code']
                .' · '.Report::publicText($account['Description']);
        }
        $selectedSide=$accounts!==[]?array_key_first($accounts):null;
        if ($subledger!==[] && (count($accounts)!==1 || $selectedSide==='either')) {
            throw new \InvalidArgumentException('Для отбора по субконто в шахматной ведомости укажите счёт только по дебету или только по кредиту.');
        }
        $guard();
        $rows=$this->odata->readAccountingMatrix($organization,$period,$scope['Dr']??[],$scope['Cr']??[],$scope['either']??[],
            self::subledgerKeys($subledger));
        $pairs=[];
        $total='0.000000';
        foreach ($rows as $row) {
            $dr=$row['AccountDr_Key'];
            $cr=$row['AccountCr_Key'];
            foreach ([$dr,$cr] as $ref) {
                if ($ref!==self::NO_PARENT && !isset($chart[$ref])) {
                    throw new \InvalidArgumentException('В оборотах есть счёт, который не найден в опубликованном плане счетов.');
                }
            }
            $amount=self::monetaryValue($row['СуммаTurnover']);
            $pairs[$dr][$cr]=bcadd($pairs[$dr][$cr]??'0',$amount,6);
            $total=bcadd($total,$amount,6);
        }
        $order=array_flip(array_keys($chart));
        $sort=static fn(string $a,string $b):int=>($order[$a]??PHP_INT_MAX)<=>($order[$b]??PHP_INT_MAX);
        uksort($pairs,$sort);
        $credits=[];
        $pairCount=0;
        foreach ($pairs as $amounts) {
            $pairCount+=count($amounts);
            foreach ($amounts as $ref=>$amount) { $credits[$ref]=bcadd($credits[$ref]??'0',$amount,6); }
        }
        uksort($credits,$sort);
        if (count($pairs)*count($credits)>10000) {
            $list=[];
            foreach ($pairs as $dr=>$amounts) {
                uksort($amounts,$sort);
                foreach ($amounts as $cr=>$amount) {
                    $list[]=['СчётДт'=>$chart[$dr]['Code']??'Без счёта','СчётКт'=>$chart[$cr]['Code']??'Без счёта','Сумма'=>$amount];
                }
            }
            $list[]=['СчётДт'=>'Итого','СчётКт'=>'','Сумма'=>$total];
            return ['matrix'=>$list,'matrix_pair_count'=>$pairCount,'matrix_total'=>$total,'matrix_labels'=>$labels,
                'matrix_columns'=>['Сумма'],'matrix_list'=>true,'subledger'=>$subledger,'rows'=>count($pairs)];
        }
        $columns=[];
        foreach ($credits as $ref=>$amount) { $columns[$ref]='Кт '.($chart[$ref]['Code']??'без счёта'); }
        $grid=[];
        $gridRow=array_fill_keys(array_values($columns),null);
        foreach ($pairs as $dr=>$amounts) {
            $grid[$dr]=['СчётДт'=>$chart[$dr]['Code']??'Без счёта']+$gridRow+['ИтогоПоДт'=>'0.000000'];
            foreach ($amounts as $cr=>$amount) {
                $grid[$dr][$columns[$cr]]=$amount;
                $grid[$dr]['ИтогоПоДт']=bcadd($grid[$dr]['ИтогоПоДт'],$amount,6);
            }
        }
        if ($grid!==[]) {
            $grid[]=['СчётДт'=>'Итого по Кт']+array_combine(array_values($columns),array_values($credits))+['ИтогоПоДт'=>$total];
        }
        return ['matrix'=>array_values($grid),'matrix_pair_count'=>$pairCount,'matrix_total'=>$total,'matrix_labels'=>$labels,
            'matrix_columns'=>[...array_values($columns),'ИтогоПоДт'],'subledger'=>$subledger,'rows'=>count($pairs)];
    }

    public function analysis(string $organization,array $period,string $code,callable $guard,array $subledger=[]): array
    {
        $chart=$this->odata->accountingChart();
        [$parent,$accounts]=self::accountScope($chart,$code);
        if ($parent['OffBalance'] || count($accounts)>8) {
            throw new \InvalidArgumentException('Для анализа выберите балансовый счёт. За один запрос можно обработать до восьми счетов с учётом субсчетов.');
        }
        $guard();
        $required=self::subledgerKeys($subledger);
        $rows=$this->odata->readAccountingLedger($organization,$period[0],$period[1],$accounts,false,$required);
        $summary=self::accountSummary($rows,count($accounts)>1,false)
            +['account'=>$parent['Code'],'name'=>$parent['Description'],'off_balance'=>false,'correspondence'=>[],
                'subledger'=>$subledger];
        if ($summary['totals']===null) { return $summary; }
        $groups=[];
        $turnovers=array_fill_keys(array_slice(self::AMOUNTS,2,2),'0.000000');
        foreach ($accounts as $account) {
            $guard();
            foreach ($this->odata->readAccountingActivity($organization,$account,$period,false,$required) as $row) {
                $correspondent=$row['BalancedAccount_Key'];
                if ($correspondent!==self::NO_PARENT && !isset($chart[$correspondent])) {
                    throw new \InvalidArgumentException('Не удалось подтвердить корреспондирующий счёт в плане счетов.');
                }
                $groups[$correspondent] ??= array_fill_keys(array_keys($turnovers),'0.000000');
                foreach ($turnovers as $field=>$amount) {
                    $value=self::monetaryValue($row[$field]);
                    $turnovers[$field]=bcadd($amount,$value,6);
                    $groups[$correspondent][$field]=bcadd($groups[$correspondent][$field],$value,6);
                }
            }
        }
        if (array_intersect_key($summary['totals'],$turnovers)!==$turnovers) {
            throw new \InvalidArgumentException('Анализ не сформирован. Обороты по корреспондирующим счетам не совпали с ОСВ.');
        }
        $rollups=$groups;
        foreach ($groups as $ref=>$values) {
            if ($ref===self::NO_PARENT) { continue; }
            $seen=[$ref=>true];
            for ($parentKey=$chart[$ref]['Parent_Key'];$parentKey!==self::NO_PARENT;$parentKey=$chart[$parentKey]['Parent_Key']) {
                if (isset($seen[$parentKey]) || !isset($chart[$parentKey])) {
                    throw new \InvalidArgumentException('Не удалось подтвердить иерархию корреспондирующего счёта.');
                }
                $seen[$parentKey]=true;
                $rollups[$parentKey] ??= array_fill_keys(array_keys($turnovers),'0.000000');
                foreach ($values as $field=>$value) { $rollups[$parentKey][$field]=bcadd($rollups[$parentKey][$field],$value,6); }
            }
        }
        foreach ($chart as $ref=>$entry) {
            if (isset($rollups[$ref])) {
                $summary['correspondence'][]=['КодСчёта'=>$entry['Code'],
                    'НазваниеСчёта'=>Report::publicText($entry['Description']),
                    'РодительскийСчёт'=>$entry['Parent_Key']===self::NO_PARENT?null:$chart[$entry['Parent_Key']]['Code']]+$rollups[$ref];
            }
        }
        if (isset($groups[self::NO_PARENT])) {
            $summary['correspondence'][]=['КодСчёта'=>'','НазваниеСчёта'=>'Корреспондирующий счёт не указан',
                'РодительскийСчёт'=>null]+$groups[self::NO_PARENT];
        }
        return $summary;
    }

    public function card(string $organization,array $period,string $code,callable $guard,array $subledger=[]): array
    {
        $chart=$this->odata->accountingChart();
        [$parent,$accounts]=self::accountScope($chart,$code);
        if ($parent['OffBalance'] || count($accounts)!==1) {
            throw new \InvalidArgumentException('Для карточки укажите один балансовый счёт без субсчетов.');
        }
        $key=$accounts[0];
        $guard();
        $required=self::subledgerKeys($subledger);
        $balanceRows=$this->odata->readAccountingLedger($organization,$period[0],$period[1],[$key],false,$required);
        $summary=self::accountSummary($balanceRows,false,false)
            +['account'=>$parent['Code'],'name'=>$parent['Description'],'off_balance'=>false,'postings'=>[],
                'subledger'=>$subledger];
        if ($summary['totals']===null) { return $summary; }
        $guard();
        $observed=[];
        $postings=[];
        $activity=$this->odata->readAccountingActivity($organization,$key,$period,true,$required);
        foreach ($activity as $row) {
            $sides=[];
            foreach (['Dr','Cr'] as $side) {
                if ($row['Account'.$side.'_Key']===$key && ($required===[] || self::matchesSubledger($row,$required,$side,$observed))) {
                    $sides[$side]=true;
                }
            }
            if ($sides!==[]) { $postings[]=$row+['matched_sides'=>$sides]; }
        }
        if ($activity!==[]) { self::requireObservedSubledger($required,$observed); }
        $docs=$this->odata->accountingRecorders($organization,$postings,$guard);
        $dimensions=[];
        foreach ($postings as &$row) {
            $row['document']=$docs[$row['Recorder_Type']][$row['Recorder']];
            $row['axes']=[];
            foreach (['Dr','Cr'] as $side) {
                if (!isset($row['matched_sides'][$side])) { continue; }
                $row['axes'][$side]=[];
                for ($i=1;$i<=3;$i++) {
                    $type=$row['ExtDimension'.$side.$i.'_Type'];
                    $ref=$row['ExtDimension'.$side.$i];
                    if ($type===null || $type==='' || $ref===self::NO_PARENT) { continue; }
                    if (!is_string($type) || !Report::isGuid($ref)) { throw new UpstreamError('response','1С'); }
                    $dimensions[$type][$ref]=true;
                    $row['axes'][$side][]=[$type,$ref];
                }
            }
        }
        unset($row);
        $labels=[];
        foreach ($dimensions as $type=>$refs) {
            $guard();
            $labels[$type]=$this->odata->accountingAnalyticLabels($type,array_keys($refs));
            if (array_diff_key($refs,$labels[$type])!==[]) {
                throw new \InvalidArgumentException('1С не вернула наименования всех субконто выбранного счёта.');
            }
        }
        usort($postings,static fn(array $a,array $b):int=>[$a['Period'],$a['document']['Date'],$a['LineNumber']]
            <=>[$b['Period'],$b['document']['Date'],$b['LineNumber']]);
        $total=$summary['totals'];
        $running=bcsub($total[self::AMOUNTS[0]],$total[self::AMOUNTS[1]],6);
        $debit='0.000000';
        $credit='0.000000';
        foreach ($postings as $row) {
            $amount=self::monetaryValue($row['Сумма']);
            $sides=[];
            $analytics=[];
            foreach (['Dr','Cr'] as $side) {
                $ref=$row['Account'.$side.'_Key'];
                if ($ref!==self::NO_PARENT && !isset($chart[$ref])) { throw new UpstreamError('response','1С'); }
                $sides[$side]=$chart[$ref]['Code'] ?? '';
                $analytics[$side]=implode(' · ',array_map(static fn(array $dimension):string=>
                    Report::publicText($labels[$dimension[0]][$dimension[1]]),$row['axes'][$side] ?? []));
            }
            $dr=isset($row['matched_sides']['Dr'])?$amount:'0';
            $cr=isset($row['matched_sides']['Cr'])?$amount:'0';
            $debit=bcadd($debit,$dr,6);
            $credit=bcadd($credit,$cr,6);
            $running=bcadd($running,bcsub($dr,$cr,6),6);
            $summary['postings'][]=['Period'=>substr($row['Period'],0,19),'ДокументВид'=>$row['document']['label'],
                'ДокументДата'=>substr($row['document']['Date'],0,10),'ДокументНомер'=>Report::publicText($row['document']['Number']),
                'СчётДт'=>$sides['Dr'],'СчётКт'=>$sides['Cr'],'СубконтоДт'=>$analytics['Dr'],'СубконтоКт'=>$analytics['Cr'],
                'СуммаTurnoverDr'=>$dr,'СуммаTurnoverCr'=>$cr,'ТекущееСальдо'=>$running];
        }
        if ($debit!==$total[self::AMOUNTS[2]] || $credit!==$total[self::AMOUNTS[3]]
            || $running!==bcsub($total[self::AMOUNTS[4]],$total[self::AMOUNTS[5]],6)) {
            throw new \InvalidArgumentException('Карточка не сформирована. Проводки и остаток не совпали с ОСВ.');
        }
        return $summary;
    }

    private function analytics(array $rows,array $chart,array $axes,bool $offBalance,bool $expanded=false): array
    {
        $types=array_flip(self::ANALYTICS_TYPES);
        $descriptions=[];
        $groups=[];
        $observed=[];
        $depthLimit=$axes===['counterparties'] || $axes===['bank_accounts']?1:2;
        foreach ($rows as $row) {
            if (($row['ExtDimension3_Type'] ?? null)!==null && $row['ExtDimension3_Type']!=='') {
                throw new \InvalidArgumentException('Для этого счёта требуется ещё один вид субконто. Детализация пока недоступна.');
            }
            $identity=[$row['Account_Key']];
            for ($depth=1;$depth<=$depthLimit;$depth++) {
                $type=$row['ExtDimension'.$depth.'_Type'];
                if ($type===null || $type==='') { break; }
                if (!isset($types[$type])) {
                    throw new \InvalidArgumentException('Тип субконто ещё не подключён к бухгалтерскому отчёту.');
                }
                $observed[$types[$type]]=true;
                $key=$row['ExtDimension'.$depth];
                if (!Report::isGuid($key)) {
                    throw new \InvalidArgumentException('В 1С не удалось однозначно определить ссылку субконто.');
                }
                $identity[]=[$type,$key];
                $hash=json_encode($identity,JSON_THROW_ON_ERROR);
                $groups[$hash] ??= ['identity'=>$identity,'rows'=>[]];
                $groups[$hash]['rows'][]=$row;
                if ($key!==self::NO_PARENT) { $descriptions[$type][$key]=true; }
            }
        }
        if ($groups===[] || ($axes!==['all'] && array_diff($axes,array_keys($observed))!==[])) {
            throw new \InvalidArgumentException('У выбранного счёта нет запрошенного разреза субконто.');
        }
        $labels=[];
        foreach ($descriptions as $type=>$keys) {
            $labels[$type]=$this->odata->accountingAnalyticLabels($type,array_keys($keys));
            if (array_diff_key($keys,$labels[$type])!==[]) {
                throw new \InvalidArgumentException('Не удалось получить все наименования субконто. Детализация не сформирована.');
            }
        }
        $result=[];
        foreach ($groups as $group) {
            $totals=self::totals($group['rows'],$expanded);
            if (!$offBalance && !$expanded) { $totals=self::netBalances($totals,false); }
            if (array_filter($totals,static fn(string $amount): bool=>bccomp($amount,'0',6)!==0)===[]) { continue; }
            $account=$group['identity'][0];
            $levels=array_slice($group['identity'],1);
            $names=[];
            foreach ($levels as [$type,$key]) {
                $label=trim($labels[$type][$key] ?? '');
                $names[]=$label===''?'Не указано':Report::publicText($label);
            }
            $result[]=['КодСчёта'=>$chart[$account]['Code'],'Субконто1'=>$names[0],'Субконто2'=>$names[1] ?? null]+$totals;
        }
        return $result;
    }

    /** @return array{accounts: array, totals: ?array, rows: int} */
    public function statement(string $organization,array $period): array
    {
        $chart=$this->odata->accountingChart();
        $rows=$this->odata->readAccountingLedger($organization,$period[0],$period[1],[]);
        if ($rows===[]) { return ['accounts'=>[],'totals'=>null,'rows'=>0]; }
        $raw=[];
        foreach ($rows as $row) {
            $account=$row['Account_Key'];
            if (!isset($chart[$account])) {
                throw new \InvalidArgumentException('ОСВ не рассчитана. У строки регистра нет счёта в опубликованном плане.');
            }
            $raw[$account][]=$row;
        }
        $data=[];
        foreach ($raw as $account=>$entries) {
            $content=self::totals($entries);
            $parents=[];
            for ($cursor=$account;$cursor!==self::NO_PARENT;$cursor=$chart[$cursor]['Parent_Key']) {
                if (isset($parents[$cursor]) || !isset($chart[$cursor])
                    || $chart[$cursor]['OffBalance']!==$chart[$account]['OffBalance']) {
                    throw new \InvalidArgumentException('ОСВ не рассчитана. Не удалось подтвердить иерархию счетов.');
                }
                $parents[$cursor]=true;
                $data[$cursor] ??= array_fill_keys(self::AMOUNTS,'0');
                foreach ($content as $field=>$amount) {
                    $data[$cursor][$field]=bcadd($data[$cursor][$field],$amount,6);
                }
            }
        }
        $children=array_fill_keys(array_column($chart,'Parent_Key'),true);
        $totals=null;
        $accounts=[];
        foreach ($chart as $key=>$entry) {
            if (!isset($data[$key])) { continue; }
            $values=$entry['OffBalance']?$data[$key]:self::netBalances($data[$key],isset($children[$key]));
            $accounts[]=['code'=>$entry['Code'],'name'=>$entry['Description'],'off_balance'=>$entry['OffBalance'],
                'parent'=>$entry['Parent_Key']===self::NO_PARENT?null:$chart[$entry['Parent_Key']]['Code'],'values'=>$values];
            if (!$entry['OffBalance'] && $entry['Parent_Key']===self::NO_PARENT) {
                $totals ??= array_fill_keys(self::AMOUNTS,'0');
                foreach ($values as $field=>$value) { $totals[$field]=bcadd($totals[$field],$value,6); }
            }
        }
        return ['accounts'=>$accounts,'totals'=>$totals,'rows'=>count($rows)];
    }

    public static function response(array $data,string $organization,array $period,bool $excel): array
    {
        $organization=Report::publicText($organization);
        $title='Бухгалтерский учёт. '.match (true) {
            isset($data['settlement_accounts'])=>'Расчёты и авансы по субсчетам 60 и 62',
            isset($data['matrix'])=>'Шахматная ведомость',isset($data['postings'])=>'Карточка счёта',
            isset($data['correspondence'])=>'Анализ счёта',default=>'Оборотно-сальдовая ведомость',
        };
        $scopeLabels=['Организация — '.$organization];
        if (isset($data['account'])) {
            $scopeLabels[]='Счёт — '.$data['account'].' · '.Report::publicText($data['name']);
        }
        foreach ($data['subledger']??[] as $catalog=>$selection) {
            $label=['counterparties'=>'Контрагент','contracts'=>'Договор'][$catalog]??'Субконто';
            $scopeLabels[]=$label.' — '.Report::publicText($selection['name']);
        }
        $scopeLabels=[...$scopeLabels,...($data['matrix_labels']??[])];
        $span=['start'=>$period[0],'end_inclusive'=>$period[1]];
        $lines=[$title,implode('. ',$scopeLabels),Report::period(['period'=>$span])['text']];
        if ($data['rows']===0) {
            $lines[]='По указанным условиям 1С не вернула бухгалтерских строк.';
            return ['text'=>implode("\n",$lines),'attachment'=>null];
        }
        if (isset($data['settlement_accounts'])) {
            $warning='Показаны только четыре субсчёта БУ в валюте регламентированного учёта. Другие счета и управленческие взаиморасчёты в отчёт не входят.';
            $lines[]=$warning;
            foreach ($data['settlement_accounts'] as $entry) {
                $balance=$entry['Примечание']!==''?$entry['Примечание']:
                    'сальдо на конец · Дт '.Report::number($entry['СуммаClosingBalanceDr'],2)
                        .', Кт '.Report::number($entry['СуммаClosingBalanceCr'],2);
                $lines[]=$entry['КодСчёта'].' · '.$entry['НазваниеСчёта'].' — '.$balance.'.';
            }
            return ['text'=>implode("\n",$lines),'attachment'=>$excel?[
                'kind'=>'report','title'=>$title,'organization'=>$organization,'scope_labels'=>$scopeLabels,
                'tables'=>[['source'=>'accounting_ledger','rows'=>$data['settlement_accounts'],'period'=>$span,'partial'=>false,
                    'currency'=>'регламентированного учёта','number_fields'=>self::AMOUNTS]],'comparison'=>null,'warnings'=>[$warning],
            ]:null];
        }
        if (isset($data['matrix'])) {
            $lines[]='Оборот в валюте регламентированного учёта — '.Report::number($data['matrix_total'],2).'.';
            $lines[]='Пар счетов — '.$data['matrix_pair_count'].'.';
            $warnings=($data['matrix_list']??false)?['Из-за ширины таблицы Excel содержит полный список пар Дт и Кт.']:[];
            foreach ($warnings as $warning) { $lines[]=$warning; }
            return ['text'=>implode("\n",$lines),'attachment'=>$excel?[
                'kind'=>'report','title'=>$title,'organization'=>$organization,'scope_labels'=>$scopeLabels,
                'tables'=>[['source'=>'accounting_matrix','rows'=>$data['matrix'],'period'=>$span,'partial'=>false,
                    'currency'=>'регламентированного учёта','number_fields'=>$data['matrix_columns']]],'comparison'=>null,'warnings'=>$warnings,
            ]:null];
        }
        $tables=[];
        $entries=$data['accounts'] ?? [];
        foreach (['accounting_ledger'=>false,'accounting_off_balance'=>true] as $alias=>$offBalance) {
            $rows=[];
            foreach ($entries as $account) {
                if ($account['off_balance']!==$offBalance) { continue; }
                $rows[]=['КодСчёта'=>$account['code'],'НазваниеСчёта'=>Report::publicText($account['name']),
                    'РодительскийСчёт'=>$account['parent']]+$account['values'];
            }
            if ($data['totals']!==null && ($data['off_balance'] ?? false)===$offBalance) {
                $rows[]=['КодСчёта'=>$data['account'] ?? '','НазваниеСчёта'=>'Итого',
                    'РодительскийСчёт'=>null]+$data['totals'];
            }
            if ($rows!==[]) {
                $tables[]=['source'=>$alias,'rows'=>$rows,'period'=>$span,'partial'=>false,
                    'currency'=>'регламентированного учёта','number_fields'=>self::AMOUNTS];
            }
        }
        $amount=$data['totals'];
        $lines[]='Валюта регламентированного учёта.';
        if ($amount!==null) {
            if (isset($data['expanded_totals'])) { $lines[]='Свёрнутый итог'; }
            foreach ([[0,'Сальдо на начало'],[2,'Обороты'],[4,'Сальдо на конец']] as [$first,$label]) {
                $debit=Report::number($amount[self::AMOUNTS[$first]],2);
                $credit=Report::number($amount[self::AMOUNTS[$first+1]],2);
                $lines[]=$label.' · Дт '.$debit.', Кт '.$credit.'.';
            }
        }
        if (isset($data['expanded_totals'])) {
            $expanded=$data['expanded_totals'];
            $lines[]='Развёрнутый итог';
            foreach ([[0,'Сальдо на начало'],[4,'Сальдо на конец']] as [$first,$label]) {
                $lines[]=$label.' · Дт '.Report::number($expanded[self::AMOUNTS[$first]],2)
                    .', Кт '.Report::number($expanded[self::AMOUNTS[$first+1]],2).'.';
            }
            $tables[]=['source'=>'accounting_expanded','rows'=>[...$data['expanded_accounts'],
                ['КодСчёта'=>$data['account'],'НазваниеСчёта'=>'Итого развёрнутое']+$expanded],
                'period'=>$span,'partial'=>false,'currency'=>'регламентированного учёта','number_fields'=>self::AMOUNTS];
        }
        if (count($entries)>12 && !$excel) { $lines[]='Выгрузите отчёт в Excel, чтобы посмотреть счета и субсчета.'; }
        if (isset($data['analytics'])) {
            $lines[]='Строки по субконто — '.count($data['analytics']).'.';
            $tables[]=['source'=>'accounting_analytics','rows'=>$data['analytics'],'period'=>$span,'partial'=>false,
                'currency'=>'регламентированного учёта','number_fields'=>self::AMOUNTS];
        }
        $warnings=[];
        if (isset($data['correspondence'])) {
            $warnings[]='Строки родительских счетов включают субсчета. Общий итог рассчитан отдельно без повторного суммирования.';
            $rows=$data['correspondence'];
            $lines[]='Строки по корреспондирующим счетам — '.count($rows).'.';
            foreach (array_slice($rows,0,8) as $row) {
                $lines[]=trim($row['КодСчёта'].' '.$row['НазваниеСчёта']).' · Дт '.Report::number($row['СуммаTurnoverDr'],2)
                    .', Кт '.Report::number($row['СуммаTurnoverCr'],2).'.';
            }
            if (count($rows)>8 && !$excel) { $lines[]='Запросите Excel, чтобы посмотреть все строки.'; }
            foreach ($warnings as $warning) { $lines[]=$warning; }
            if ($rows!==[]) {
                $tables[]=['source'=>'accounting_correspondence','rows'=>$rows,'period'=>$span,'partial'=>false,
                    'currency'=>'регламентированного учёта','number_fields'=>array_slice(self::AMOUNTS,2,2)];
            }
        }
        if (isset($data['postings'])) {
            $rows=$data['postings'];
            $lines[]='Проводок за период — '.count($rows).'.';
            $warning='Субконто показано для выбранного счёта. Текущее сальдо со знаком минус означает кредитовый остаток.';
            $warnings[]=$warning;
            $lines[]=$warning;
            if ($rows!==[]) {
                if (!$excel) { $lines[]='Запросите Excel, чтобы посмотреть проводки и текущее сальдо.'; }
                $tables[]=['source'=>'accounting_postings','rows'=>$rows,'period'=>$span,'partial'=>false,
                    'currency'=>'регламентированного учёта','number_fields'=>['СуммаTurnoverDr','СуммаTurnoverCr','ТекущееСальдо']];
            }
        }
        return ['text'=>implode("\n",$lines),'attachment'=>$excel?[
            'kind'=>'report','title'=>$title,'organization'=>$organization,'scope_labels'=>$scopeLabels,
            'tables'=>$tables,'comparison'=>null,'warnings'=>$warnings,
        ]:null];
    }

    private static function totals(array $rows,bool $expanded=false): array
    {
        $amounts=array_fill_keys(self::AMOUNTS,'0');
        foreach ($rows as $row) {
            foreach ($amounts as $field=>$amount) {
                $resource=$expanded?(self::EXPANDED_AMOUNTS[$field]??$field):$field;
                $amounts[$field]=bcadd($amount,self::monetaryValue($row[$resource]),6);
            }
        }
        return $amounts;
    }

    private static function monetaryValue(mixed $value): string
    {
        if ((!is_string($value) && !is_int($value)) || !preg_match('/^-?[0-9]{1,15}(?:\.[0-9]{1,6})?$/D',(string)$value)) {
            throw new \InvalidArgumentException('Бухгалтерская сумма отсутствует или имеет несовместимый формат.');
        }
        return (string)$value;
    }

    private static function netBalances(array $amounts,bool $rollUp): array
    {
        foreach ([['СуммаOpeningBalanceDr','СуммаOpeningBalanceCr'],['СуммаClosingBalanceDr','СуммаClosingBalanceCr']] as [$debit,$credit]) {
            if (!$rollUp && (bccomp($amounts[$debit],'0',6)===0 || bccomp($amounts[$credit],'0',6)===0)) { continue; }
            $net=bcsub($amounts[$debit],$amounts[$credit],6);
            $negative=bccomp($net,'0',6)<0;
            $amounts[$debit]=$negative?'0':$net;
            $amounts[$credit]=$negative?bcsub('0',$net,6):'0';
        }
        return $amounts;
    }
}

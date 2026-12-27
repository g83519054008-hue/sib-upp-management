<?php
declare(strict_types=1);
namespace Sib\Management;

final class OData
{
    private const PURCHASE_PROJECT_TYPE='Catalog_Проекты';
    // Full report budget, separate from the per-GET row limit. Same for reading and reference resolution.
    private const PURCHASE_REPORT_MAX_ITEMS=1000;

    private ?array $reportScope=null;
    private array $projectPurchaseKinds=[];

    public function projectPurchaseClassification(string $organization): array
    {
        $entries=$this->cfg['project_purchase_classification'][$organization]??null;
        if (!is_array($entries) || !array_is_list($entries) || $entries===[] || count($entries)>48) {
            throw new \InvalidArgumentException('Для этой организации нет подтверждённого профиля классификации закупок.');
        }
        $codes=[];
        foreach ($entries as $entry) {
            if (!is_array($entry) || !is_string($entry['code']??null) || !preg_match('/^[0-9]{1,16}$/D',$entry['code'])
                || !in_array($entry['group']??null,['materials','equipment','goods','services','own_intermediates','finished_goods','tolling_materials'],true)
                || !is_bool($entry['historical']??null) || !is_bool($entry['construction']??null)
                || ($entry['construction'] && $entry['group']!=='materials') || isset($codes[$entry['code']])) {
                throw new \InvalidArgumentException('Профиль классификации закупок требует проверки.');
            }
            $codes[$entry['code']]=$entry;
        }
        $found=[];
        foreach (array_chunk(array_values($codes),12) as $batch) {
            $wanted=array_column($batch,'code');
            $condition=implode(' or ',array_map(fn(string $code):string=>'Code eq '.$this->literal($code,'string'),$wanted));
            $page=$this->lookupRows(['entity'=>'Catalog_ВидыНоменклатуры'],['Ref_Key','Code','DeletionMark'],$condition,count($batch));
            if ($page['partial'] || $page['row_count']!==count($batch)) { throw new UpstreamError('response','1С'); }
            $seen=[];
            foreach ($page['rows'] as $row) {
                $code=$row['Code'];
                if (!Report::isGuid($row['Ref_Key']) || !in_array($code,$wanted,true) || isset($seen[$code])
                    || !is_bool($row['DeletionMark']) || ($row['DeletionMark'] && !$codes[$code]['historical'])
                    || isset($found[strtolower($row['Ref_Key'])])) {
                    throw new UpstreamError('scope_mismatch','1С');
                }
                $seen[$code]=true;
                $found[strtolower($row['Ref_Key'])]=$codes[$code];
            }
        }
        return $found;
    }

    public function selectProjectPurchaseKinds(array $keys): void
    {
        if ($keys===[] || count($keys)>16) {
            throw new \InvalidArgumentException('В профиле нет подтверждённых видов для этого отбора.');
        }
        $this->projectPurchaseKinds=array_values(array_unique($keys));
    }

    public function requireReportScope(array $resolved): void
    {
        $this->reportScope=$resolved;
    }

    private function verifyReportScope(array $filters): void
    {
        foreach ($this->reportScope ?? [] as $field=>$value) {
            $matching=array_values(array_filter($filters,static fn(array $f): bool=>($f['field'] ?? null)===$field));
            if (count($matching)!==1 || ($matching[0]['op'] ?? null)!=='eq' ||
                ($matching[0]['value'] ?? null)!==$value) {
                throw new \InvalidArgumentException('Обязательный отбор не совпал с планом отчёта.');
            }
        }
    }

    private function verifyScopedRows(array $rows): void
    {
        foreach ($this->reportScope ?? [] as $field=>$value) {
            foreach ($rows as $row) {
                if ($field==='warehouse_any') {
                    if (!array_key_exists('СкладОтправитель_Key',$row) || !array_key_exists('СкладПолучатель_Key',$row)) { continue; }
                    $actual=[$row['СкладОтправитель_Key'],$row['СкладПолучатель_Key']];
                } else {
                    if (!array_key_exists($field,$row)) { continue; }
                    $actual=[$row[$field]];
                }
                if (!in_array(strtolower((string)$value),array_map(static fn($v)=>strtolower((string)$v),$actual),true)) {
                    throw new UpstreamError('scope_mismatch','1С');
                }
            }
        }
    }
    /** Named user scopes, shared by the prepared and generic paths. */
    public const NAMED_SCOPE_FIELDS = [
        'organizations'=>'Организация_Key','counterparties'=>'Контрагент_Key','contracts'=>'ДоговорКонтрагента_Key',
        'projects'=>'Проект_Key','warehouses'=>'Склад_Key','departments'=>'Подразделение_Key','products'=>'Номенклатура_Key',
        'cash_articles'=>'СтатьяДвиженияДенежныхСредств_Key',
    ];

    private const REFERENCE_SOURCES = [
        'Организация_Key'=>'organizations', 'Контрагент_Key'=>'counterparties',
        'Номенклатура_Key'=>'products', 'Склад_Key'=>'warehouses', 'Подразделение_Key'=>'departments',
        'СкладОтправитель_Key'=>'warehouses','СкладПолучатель_Key'=>'warehouses',
        'Проект_Key'=>'projects', 'СтатьяДвиженияДенежныхСредств_Key'=>'cash_articles',
        'ак_СтатусЗаказа_Key'=>'production_statuses', 'ВалютаДокумента_Key'=>'currencies',
        'ВалютаВзаиморасчетов_Key'=>'currencies', 'ДоговорКонтрагента_Key'=>'contracts',
        'ХарактеристикаНоменклатуры_Key'=>'product_characteristics', 'СерияНоменклатуры_Key'=>'product_series',
        'Качество_Key'=>'stock_quality', 'ЕдиницаХраненияОстатков_Key'=>'storage_units',
        'ЗаказНаПроизводство_Key'=>'production_orders',
        'ЗаказПокупателя'=>'customer_order_documents', 'ЗаказПоставщику'=>'supplier_order_documents',
    ];
    private const RECORDERS = [
        'РеализацияТоваровУслуг'=>'Реализация товаров и услуг',
        'ПоступлениеТоваровУслуг'=>'Поступление товаров и услуг',
        'ПлатежноеПоручениеВходящее'=>'Входящее платёжное поручение',
        'ПлатежноеПоручениеИсходящее'=>'Исходящее платёжное поручение',
        'ПлатежныйОрдерПоступлениеДенежныхСредств'=>'Поступление денежных средств',
        'ПлатежныйОрдерСписаниеДенежныхСредств'=>'Списание денежных средств',
        'ПриходныйКассовыйОрдер'=>'Приходный кассовый ордер',
        'РасходныйКассовыйОрдер'=>'Расходный кассовый ордер',
        'КорректировкаДолга'=>'Корректировка долга',
        'КорректировкаРеализации'=>'Корректировка реализации',
        'КорректировкаПоступления'=>'Корректировка поступления',
        'ВозвратТоваровОтПокупателя'=>'Возврат товаров от покупателя',
        'ВозвратТоваровПоставщику'=>'Возврат товаров поставщику',
    ];
    private string $base;
    private array $sources;
    private array $virtualSources;
    private array $referenceCatalogs;
    private int $cap;
    private int $lookupRequests = 0;
    private int $accountingLookupRequests = 0;
    private array $referenceCache = [];
    private array $productUnits = [];

    public function __construct(private Transport $http, private array $cfg, private ?Journal $journal=null)
    {
        $this->base = Config::url((string)($cfg['base_url'] ?? ''), !($cfg['allow_internal_http'] ?? false));
        $this->sources = $cfg['sources'] ?? [];
        $this->virtualSources = $cfg['virtual_sources'] ?? [];
        $this->referenceCatalogs = $cfg['reference_catalogs'] ?? [];
        $this->cap = min(1000, max(1, (int)($cfg['max_rows'] ?? 200)));
        if (!is_array($this->sources) || !is_array($this->virtualSources)) { throw new \InvalidArgumentException('Invalid sources'); }
    }

    private ?PublishedSchema $publishedSchema=null;
    private bool $metadataAttempted=false;

    public function publishedSchema(): ?PublishedSchema
    {
        if ($this->metadataAttempted) { return $this->publishedSchema; }
        $this->metadataAttempted=true;
        if (!$this->http instanceof MetadataTransport) { return null; }
        $auth=[(string)($this->cfg['username']??''),(string)($this->cfg['password']??'')];
        if (in_array('',$auth,true)) { throw new UpstreamError('configuration','1С'); }
        return $this->publishedSchema=new PublishedSchema($this->http->metadata($this->base.'/$metadata',$auth));
    }

    /** Generic published-schema read, independent of the verified reporting profile. */
    public function readPublished(array $a):array
    {
        $schema=$this->publishedSchema();
        $s=$schema?->describe($a['source']);
        if ($s===null) { throw new \InvalidArgumentException('Источник отсутствует в $metadata'); }
        $fields=$a['fields']; $filters=$a['filters']; $limit=$a['limit']; $skip=$a['skip']??0;
        $order=$a['order_by']??[]; $stable=false;
        if ($limit<1 || $limit>$this->cap || $skip<0 || $skip>10000 || $fields===[] || count($fields)>24
            || count($filters)>16 || array_diff($fields,array_keys($s['fields']))!==[]) {
            throw new \InvalidArgumentException('Недопустимые поля или размер чтения');
        }
        $parts=[]; $accountParts=[];
        foreach ($filters as $f) {
            $field=$f['field']; $op=$f['op']; $type=$s['filter_fields'][$field]??null;
            if ($type===null || !in_array($op,['eq','ne','gt','ge','lt','le','contains'],true)) {
                throw new \InvalidArgumentException('Недопустимый фильтр: '.$field);
            }
            $value=$f['value'];
            if (($s['account_condition']??false) && $field==='Account_Key') {
                if (!in_array($op,['eq','ne'],true) || isset($f['cast'])) { throw new \InvalidArgumentException('Account_Key: eq/ne'); }
                $accountParts[]='Account_Key '.$op.' '.$this->literal($value,'guid');
                continue;
            }
            if (isset($f['cast'])) {
                $target=$schema->describe($f['cast']);
                if ($type!=='string' || !isset($s['filter_fields'][$field.'_Type']) || $target===null
                    || $target['kind']!=='published_rows' || ($target['fields']['Ref_Key']??null)!=='guid'
                    || !in_array($op,['eq','ne'],true)) {
                    throw new \InvalidArgumentException('Недопустимый тип составной ссылки: '.$field);
                }
                $literal='cast('.$this->literal($value,'guid').', '.$this->literal($target['entity'],'string').')';
            } else {
                if ($type==='bool' && in_array($value,['true','false'],true)) { $value=$value==='true'; }
                if ($type==='date' && is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/D',$value)) { $value.='T00:00:00'; }
                $literal=$this->literal($value,$type);
            }
            if ($op==='contains') {
                if ($type!=='string' || isset($f['cast'])) { throw new \InvalidArgumentException('contains допустим только для строк'); }
                $parts[]='substringof('.$literal.','.self::identifier($field).')';
            } else { $parts[]=self::identifier($field).' '.$op.' '.$literal; }
        }
        $q=['$format'=>'json','$select'=>implode(',',array_map([self::class,'identifier'],$fields)),'$top'=>$limit+1];
        $path=$this->base.'/'.rawurlencode(self::identifier($s['entity']));
        $period=null;
        if ($s['kind']==='published_virtual') {
            $dims=$a['dimensions']??[];
            if ($dims===[] || count($dims)>12 || array_diff($dims,$s['dimensions'])!==[] || $skip!==0 || $order!==[]) {
                throw new \InvalidArgumentException('Укажи опубликованные dimensions; виртуальное чтение без skip/order_by');
            }
            $end=$a['end']??'';
            $date=static function(string $value): \DateTimeImmutable {
                $d=\DateTimeImmutable::createFromFormat('!Y-m-d',$value);
                if (!$d || $d->format('Y-m-d')!==$value) { throw new \InvalidArgumentException('Нужна дата YYYY-MM-DD'); }
                return $d;
            };
            $last=$date($end);
            if ($s['function']==='Balance') {
                if (isset($a['start']) && $a['start']!=='') { throw new \InvalidArgumentException('Balance: только end, начало дня'); }
                $q['Period']=$this->literal($end.'T00:00:00','date');
                $period=['as_of_start_of_day'=>$end];
            } else {
                $start=$a['start']??''; $first=$date($start);
                if ($first>$last || $first->diff($last)->days>365) { throw new \InvalidArgumentException('Интервал до 366 дней'); }
                $q['StartPeriod']=$this->literal($start.'T00:00:00','date');
                $q['EndPeriod']=$this->literal($end.'T23:59:59','date');
                $period=['start'=>$start,'end_inclusive'=>$end];
            }
            $path.='/'.$s['function'];
            $q['Dimensions']=$this->literal(implode(',',$dims),'string');
            if ($accountParts!==[]) { $q['AccountCondition']=$this->literal(implode(' and ',$accountParts),'string',8192); }
            if ($parts!==[]) { $q['Condition']=$this->literal(implode(' and ',$parts),'string',8192); }
        } else {
            if (isset($a['dimensions']) || isset($a['start']) || isset($a['end'])) {
                throw new \InvalidArgumentException('Для обычных строк используй явные filters, не period/dimensions');
            }
            if (count($order)>8) { throw new \InvalidArgumentException('Не более 8 полей сортировки'); }
            $sort=[];
            foreach ($order as $item) {
                $field=$item['field']??''; $direction=$item['direction']??'';
                if (!isset($s['fields'][$field]) || !in_array($direction,['asc','desc'],true) || isset($sort[$field])) {
                    throw new \InvalidArgumentException('Недопустимое поле или направление сортировки');
                }
                $sort[$field]=self::identifier($field).' '.$direction;
            }
            $stable=$s['keys']!==[] && array_diff($s['keys'],array_keys($s['fields']))===[];
            if ($stable) {
                foreach ($s['keys'] as $key) { $sort[$key]??=self::identifier($key).' asc'; }
            }
            if ($sort!==[]) { $q['$orderby']=implode(',',$sort); }
            if ($skip>0) {
                if (!$stable) { throw new \InvalidArgumentException('У источника нет стабильного ключа для skip'); }
                $q['$skip']=$skip;
            }
            if ($parts!==[]) { $q['$filter']=implode(' and ',$parts); }
        }
        $r=$this->fetchRows($path.'?'.http_build_query($q,'','&',PHP_QUERY_RFC3986),$fields,$limit);
        $r['has_more']=$r['partial'];
        $r['next_skip']=$stable && $r['has_more'] && $r['row_count']===$limit && $skip+$limit<=10000 ? $skip+$limit : null;
        $r['partial']=$r['partial']||$skip>0;
        return ['source'=>$a['source'],'filters'=>$filters,'period'=>$period,'skip'=>$skip,
            'function'=>$s['function'],'dimensions'=>$a['dimensions']??[],
            'number_fields'=>array_keys(array_intersect_key(array_filter($s['fields'],static fn($type)=>$type==='number'),array_flip($fields))),
            'currency'=>null,'published_read'=>true,'methodology_note'=>'Прямое чтение опубликованного источника; соответствие бухгалтерскому показателю не подтверждено.']+$r;
    }

    /** Explicit batch lookup by locally held keys. No individual row is sent to AI unless selected. */
    public function readPublishedReferences(string $alias,array $fields,array $refs):array
    {
        $s=$this->publishedSchema()?->describe($alias);
        if ($s===null || $s['kind']!=='published_rows' || ($s['fields']['Ref_Key']??null)!=='guid'
            || count($fields)>9 || array_diff($fields,array_keys($s['fields']))!==[]
            || count($refs)>$this->cap || $refs===[]) { throw new \InvalidArgumentException('Нужны опубликованный справочник/документ, поля и ссылки'); }
        $fields=array_values(array_unique(['Ref_Key',...$fields]));
        $out=[];
        foreach (array_chunk(array_values(array_unique($refs)),min(12,$this->cap)) as $chunk) {
            $parts=array_map(fn($id)=>'Ref_Key eq '.$this->literal($id,'guid'),$chunk);
            $q=['$format'=>'json','$select'=>implode(',',$fields),'$filter'=>implode(' or ',$parts),'$top'=>count($chunk)+1];
            $r=$this->fetchRows($this->base.'/'.rawurlencode(self::identifier($s['entity'])).'?'.http_build_query($q,'','&',PHP_QUERY_RFC3986),$fields,count($chunk));
            if ($r['partial']) { throw new UpstreamError('response','1С'); }
            foreach ($r['rows'] as $row) {
                $id=strtolower((string)$row['Ref_Key']);
                if (!in_array($id,$chunk,true) || isset($out[$id])) { throw new UpstreamError('response','1С'); }
                $out[$id]=$row;
            }
        }
        return $out;
    }

    public static function identifier(string $id): string
    {
        if (!preg_match('/^[\p{L}_][\p{L}\p{N}_]{0,127}$/uD', $id)) {
            throw new \InvalidArgumentException('Invalid OData identifier');
        }
        return $id;
    }

    public function rowLimit(): int { return $this->cap; }

    public function describe(): array
    {
        $out = [];
        foreach ($this->sources as $alias => $source) {
            if (!is_string($alias) || !is_array($source) || !is_array($source['fields'] ?? null)) { continue; }
            $out[$alias] = [
                'description' => $source['description'] ?? $alias,
                'fields' => $source['fields'],
                'filter_fields' => array_values($source['filter_fields'] ?? []),
                'sum_fields' => array_values($source['sum_fields'] ?? []),
                'required_filters' => array_values($source['required_filters'] ?? []),
                'name_search' => $this->isNamedCatalog($source),
                'document_collection'=>(bool)($source['document_collection'] ?? false),
            ];
        }
        return $out;
    }

    private function isNamedCatalog(array $source): bool
    {
        return str_starts_with((string)($source['entity'] ?? ''),'Catalog_')
            && ($source['fields']['Ref_Key'] ?? '') === 'guid'
            && ($source['fields']['Description'] ?? '') === 'string'
            && ($source['fields']['DeletionMark'] ?? '') === 'bool';
    }

    private static function normalizedName(string $name, bool $legalForms): string
    {
        $name = str_replace('ё','е',mb_strtolower($name,'UTF-8'));
        $name = trim(preg_replace('/[^\p{L}\p{N}]+/u',' ',$name) ?? '');
        if ($legalForms) {
            $long='(?:общество с ограниченной ответственностью|(?:публичное |открытое |закрытое )?акционерное общество|индивидуальный предприниматель)';
            $name=trim(preg_replace('/^'.$long.'\s+|\s+'.$long.'$/u','',$name)??$name);
            $parts = explode(' ',$name);
            while (count($parts) > 1 && in_array($parts[0],['ооо','ао','пао','зао','оао','ип'],true)) { array_shift($parts); }
            while (count($parts) > 1 && in_array(end($parts),['ооо','ао','пао','зао','оао','ип'],true)) { array_pop($parts); }
            $name = implode(' ',$parts);
        }
        return $name;
    }

    private static function withinOneEdit(string $a, string $b): bool
    {
        $a = mb_str_split($a,1,'UTF-8'); $b = mb_str_split($b,1,'UTF-8');
        if (abs(count($a)-count($b)) > 1) { return false; }
        if (count($a) > count($b)) { [$a,$b] = [$b,$a]; }
        $i = 0; $j = 0; $edits = 0;
        $sameSize = count($a) === count($b);
        while ($i < count($a) && $j < count($b)) {
            if ($a[$i] === $b[$j]) { $i++; $j++; continue; }
            if (++$edits > 1) { return false; }
            if ($sameSize && ($a[$i+1] ?? null) === $b[$j] && ($b[$j+1] ?? null) === $a[$i]) {
                $i += 2; $j += 2; continue;
            }
            if ($sameSize) { $i++; }
            $j++;
        }
        return $edits + count($b) - $j <= 1;
    }

    private function lookupRows(array $source, array $fields, string $condition, int $limit, int $skip = 0): array
    {
        if ($this->lookupRequests >= 12) { throw new \RuntimeException('Lookup request limit'); }
        $this->lookupRequests++;
        return $this->fetchLookup($source,$fields,$condition,$limit,$skip);
    }

    private function fetchLookup(array $source,array $fields,string $condition,int $limit,int $skip=0): array
    {
        $query = ['$format'=>'json','$select'=>implode(',',$fields),'$filter'=>$condition,
            '$orderby'=>'Ref_Key asc','$top'=>$limit+1];
        if ($skip > 0) { $query['$skip'] = $skip; }
        $url = $this->base.'/'.rawurlencode(self::identifier($source['entity'])).'?'
            .http_build_query($query,'','&',PHP_QUERY_RFC3986);
        return $this->fetchRows($url,$fields,$limit);
    }

    private function searchPage(array $source, array $terms): array
    {
        $predicates = [];
        foreach (array_unique($terms) as $term) {
            $predicates[] = 'substringof('.$this->literal($term,'string').',Description)';
        }
        $condition = 'DeletionMark eq false';
        if (($source['fields']['IsFolder'] ?? '') === 'bool') { $condition .= ' and IsFolder eq false'; }
        $condition .= ' and ('.implode(' or ',$predicates).')';
        $pageSize = min(24,$this->cap);
        $first = $this->lookupRows($source,['Ref_Key','Description'],$condition,$pageSize);
        if (!$first['partial'] || $first['row_count'] < $pageSize) { return $first; }
        $next = $this->lookupRows($source,['Ref_Key','Description'],$condition,$pageSize,$pageSize);
        $rows = array_merge($first['rows'],$next['rows']);
        return ['rows'=>$rows,'partial'=>$next['partial'] || count(array_unique(array_column($rows,'Ref_Key'))) !== count($rows)];
    }

    public function resolveName(string $alias, string $input): array
    {
        $source = $this->source($alias);
        if (!$this->isNamedCatalog($source)) { throw new \InvalidArgumentException('Поиск по названию здесь недоступен'); }
        if (!mb_check_encoding($input,'UTF-8') || mb_strlen($input,'UTF-8') > 96) {
            throw new \InvalidArgumentException('Уточни название справочника');
        }
        if ($alias==='projects') { return $this->resolveProject($source,$input); }
        $legal = in_array($alias,['organizations','counterparties'],true);
        $name = self::normalizedName($input,$legal);
        $words = explode(' ',$name);
        usort($words,static fn($a,$b)=>mb_strlen($b) <=> mb_strlen($a));
        $anchor = $words[0];
        if (mb_strlen($anchor) < 3) {
            if ($anchor === '') { return ['status'=>'refine','candidates'=>[]]; }
            $condition = 'DeletionMark eq false and Description eq '.$this->literal(trim($input),'string');
            if (($source['fields']['IsFolder'] ?? '') === 'bool') { $condition .= ' and IsFolder eq false'; }
            $exact = $this->lookupRows($source,['Ref_Key','Description'],$condition,min(6,$this->cap));
            $candidates = [];
            foreach ($exact['rows'] as $row) {
                if (Report::isGuid($row['Ref_Key']) && is_string($row['Description']) &&
                    mb_strtolower(trim($input)) === mb_strtolower(trim($row['Description']))) {
                    $candidates[] = ['name'=>$row['Description'],'ref_key'=>strtolower($row['Ref_Key'])];
                }
            }
            if (!$exact['partial'] && count($candidates)===1) { return ['status'=>'resolved','match'=>$candidates[0]]; }
            return ['status'=>$candidates===[] || $exact['partial'] ? 'refine' : 'ambiguous','candidates'=>$candidates];
        }
        $variants = static function(string $word): array {
            $variants = [$word,str_replace('е','ё',$word)];
            $letters = mb_str_split($word,1,'UTF-8');
            foreach (array_slice(array_keys($letters,'е',true),0,3) as $i) {
                $copy = $letters; $copy[$i] = 'ё'; $variants[] = implode('',$copy);
            }
            return array_values(array_unique($variants));
        };
        $page = $this->searchPage($source,$variants($anchor));
        $rank = static function(array $rows) use ($input,$name,$legal): array {
            $matches = [];
            foreach ($rows as $row) {
                if (!is_string($row['Description']) || !is_string($row['Ref_Key'])
                    || !preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/iD',$row['Ref_Key'])) { continue; }
                $label = $row['Description'];
                $n = self::normalizedName($label,$legal);
                $score = match (true) {
                    mb_strtolower(trim($input)) === mb_strtolower(trim($label)) => 4,
                    $n === $name => 3,
                    str_contains($n,$name) => 2,
                    mb_strlen($name) >= 5 && (self::withinOneEdit($name,$n)
                        || count(array_filter(explode(' ',$n),static fn($word)=>self::withinOneEdit($name,$word))) > 0) => 1,
                    default => 0,
                };
                if ($score > 0) { $matches[strtolower($row['Ref_Key'])] = ['name'=>$label,'score'=>$score]; }
            }
            uasort($matches,static fn($a,$b)=>$b['score'] <=> $a['score']);
            return $matches;
        };
        $ranked = $rank($page['rows']);
        if ($page['partial']) {
            $exactFilter = 'DeletionMark eq false and Description eq '.$this->literal(trim($input),'string');
            if (($source['fields']['IsFolder'] ?? '') === 'bool') { $exactFilter .= ' and IsFolder eq false'; }
            $exact = $this->lookupRows($source,['Ref_Key','Description'],$exactFilter,min(6,$this->cap));
            $exactRanked = array_filter($rank($exact['rows']),static fn($match)=>$match['score'] === 4);
            if ($exactRanked !== []) {
                // A broad substring can fill both pages even when the exact title is unique.
                $ranked = $exactRanked;
                $page = $exact;
            }
        }
        if ($ranked === [] && !$page['partial'] && mb_strlen($anchor) >= 6) {
            $mid = intdiv(mb_strlen($anchor),2);
            $page = $this->searchPage($source,array_merge($variants(mb_substr($anchor,0,$mid)),
                $variants(mb_substr($anchor,$mid))));
            $ranked = $rank($page['rows']);
        }
        $candidates = [];
        foreach (array_slice($ranked,0,6,true) as $key=>$match) {
            $candidates[] = ['name'=>$match['name'],'ref_key'=>$key];
        }
        $scores = array_column($ranked,'score');
        $composite=preg_match('/(?:\s+(?:и|или)\s+|[\/;])/iu',$input)===1;
        if (!$page['partial'] && $scores !== [] && ($scores[0] > ($scores[1] ?? 0))
            && ($scores[0] >= 3 || (!$composite && count($scores) === 1))) {
            return ['status'=>'resolved','match'=>$candidates[0]];
        }
        return ['status'=>$page['partial'] ? 'refine' : ($candidates === [] ? 'not_found' : 'ambiguous'),
            'candidates'=>$candidates];
    }

    public function exactProject(string $name): ?array
    {
        $source=$this->source('projects');
        $condition='DeletionMark eq false and IsFolder eq false and Description eq '.$this->literal($name,'string');
        $result=$this->lookupRows($source,['Ref_Key','Description','DeletionMark','IsFolder'],$condition,min(2,$this->cap));
        if ($result['partial'] || $result['row_count']>1) { return null; }
        if ($result['row_count']===1) {
            $row=$result['rows'][0];
            if ($row['DeletionMark']!==false || $row['IsFolder']!==false || !Report::isGuid($row['Ref_Key'])
                || !is_string($row['Description']) || self::normalizedName($row['Description'],false)!==self::normalizedName($name,false)) {
                return null;
            }
            return ['name'=>$row['Description'],'ref_key'=>strtolower($row['Ref_Key'])];
        }
        $found=$this->resolveProject($source,$name);
        $match=$found['match']??null;
        $words=self::projectWords($name);
        if (($found['status']??null)!=='resolved' || count($words)<2
            || array_diff($words,self::projectWords($match['name']))!==[]) { return null; }
        return $match;
    }

    private static function projectWords(string $name): array
    {
        $name=self::normalizedName($name,false);
        $name=preg_replace('/\b(?:т э ц|теплоэлектроцентрал\pL*)\b/u','тэц',$name)??$name;
        $name=preg_replace('/(?<=\pL)(?=\d)|(?<=\d)(?=\pL)/u',' ',$name)??$name;
        $words=explode(' ',$name);
        return array_values(array_unique(array_filter($words,static fn(string $word):bool=>
            !in_array($word,['','в','на','по','для','и','проект','проекту','проекта','г','город','города','городе','объект'],true))));
    }

    private function resolveProject(array $source,string $input): array
    {
        $words=self::projectWords($input);
        $anchors=array_values(array_filter($words,static fn(string $word):bool=>mb_strlen($word)>=3 && !ctype_digit($word)));
        if ($anchors===[]) { return ['status'=>'refine','candidates'=>[]]; }
        usort($anchors,static fn(string $a,string $b):int=>mb_strlen($b)<=>mb_strlen($a));
        $terms=[];
        foreach (array_slice($anchors,0,3) as $anchor) {
            $prefix=mb_strlen($anchor)>=7?mb_substr($anchor,0,mb_strlen($anchor)-3):$anchor;
            $terms[]=$prefix;
            $terms[]=str_replace('е','ё',$prefix);
            if ($anchor==='тэц') { $terms[]='теплоэлектроцентрал'; }
        }
        $page=$this->searchPage($source,$terms);
        if ($page['partial']) {
            $exact=$this->lookupRows($source,['Ref_Key','Description'],
                'DeletionMark eq false and IsFolder eq false and Description eq '.$this->literal(trim($input),'string'),2);
            if (!$exact['partial'] && $exact['row_count']===1 && Report::isGuid($exact['rows'][0]['Ref_Key'])
                && is_string($exact['rows'][0]['Description'])
                && self::normalizedName($input,false)===self::normalizedName($exact['rows'][0]['Description'],false)) {
                return ['status'=>'resolved','match'=>['name'=>$exact['rows'][0]['Description'],'ref_key'=>strtolower($exact['rows'][0]['Ref_Key'])]];
            }
        }
        $matches=[];
        foreach ($page['rows'] as $row) {
            if (!Report::isGuid($row['Ref_Key']) || !is_string($row['Description'])) { continue; }
            $title=$row['Description'];
            $candidate=self::projectWords($title);
            $count=0;
            foreach ($words as $word) {
                foreach ($candidate as $other) {
                    if ($word===$other || (!ctype_digit($word) && !ctype_digit($other)
                        && min(mb_strlen($word),mb_strlen($other))>=4
                        && (str_starts_with($other,$word) || str_starts_with($word,$other)
                            || (mb_strlen($word)>=7 && str_starts_with($other,mb_substr($word,0,mb_strlen($word)-3)))))) {
                        $count++;
                        break;
                    }
                }
            }
            if (self::normalizedName($input,false)===self::normalizedName($title,false)) { $score=400; }
            elseif ($count===count($words) && count(array_diff($candidate,$words))===0) { $score=300; }
            elseif ($count===count($words)) { $score=200; }
            elseif ($count>=2) { $score=$count; }
            else { continue; }
            $matches[strtolower($row['Ref_Key'])]=['name'=>$title,'score'=>$score];
        }
        uasort($matches,static fn(array $a,array $b):int=>$b['score']<=>$a['score']);
        $candidates=[];
        foreach (array_slice($matches,0,6,true) as $key=>$match) {
            $candidates[]=['name'=>$match['name'],'ref_key'=>$key];
        }
        $scores=array_column($matches,'score');
        if (!$page['partial'] && ($scores[0]??0)>=200 && $scores[0]>($scores[1]??0)) {
            return ['status'=>'resolved','match'=>$candidates[0]];
        }
        return ['status'=>$page['partial']?'refine':($candidates===[]?'not_found':'ambiguous'),'candidates'=>$candidates];
    }

    private function referenceSource(string $alias): ?array
    {
        $entity = $this->referenceCatalogs[$alias] ?? null;
        if (!isset($this->sources[$alias]) && is_string($entity) && str_starts_with($entity,'Catalog_')) {
            return ['entity'=>$entity,'fields'=>['Ref_Key'=>'guid','Description'=>'string','DeletionMark'=>'bool']];
        }
        return $this->sources[$alias] ?? null;
    }

    public function newStockQuality(): ?string
    {
        $source=$this->referenceSource('stock_quality');
        if ($source===null) { return null; }
        $data=$this->lookupRows($source,['Ref_Key','Description'],
            'DeletionMark eq false and Description eq '.$this->literal('Новый','string'),2);
        $key=$data['rows'][0]['Ref_Key'] ?? null;
        if ($data['partial'] || count($data['rows'])!==1 || ($data['rows'][0]['Description'] ?? '')!=='Новый'
            || !Report::isGuid($key) || $key==='00000000-0000-0000-0000-000000000000') { return null; }
        return strtolower($key);
    }

    public function resolveRefs(string $alias, array $refs): array
    {
        $source = $this->referenceSource($alias);
        if ($source === null) { throw new \InvalidArgumentException('Справочник ссылок не разрешён'); }
        $labelField = $this->isNamedCatalog($source) ? 'Description' :
            (str_starts_with($source['entity'],'Document_') && isset($source['fields']['Number']) ? 'Number' : null);
        if ($labelField === null || $refs === [] || count($refs) > min(12,$this->cap)) {
            throw new \InvalidArgumentException('Недопустимый объём расшифровки ссылок');
        }
        $conditions = []; $keys = [];
        $cache = &$this->referenceCache[$alias];
        if (!is_array($cache)) { $cache = []; }
        foreach (array_unique($refs,SORT_REGULAR) as $id) {
            $predicate = 'Ref_Key eq '.$this->literal($id,'guid');
            $key = strtolower($id);
            $keys[$key] = true;
            if (!array_key_exists($key,$cache)) { $conditions[$key] = $predicate; }
        }
        if ($conditions === []) { return array_filter(array_intersect_key($cache,$keys)); }
        $fields = ['Ref_Key',$labelField];
        $unitField = 'ЕдиницаХраненияОстатков_Key';
        if ($alias === 'products' && isset($source['fields'][$unitField],$this->referenceCatalogs['storage_units'])) {
            $fields[] = $unitField;
        }
        $data = $this->lookupRows($source,$fields,implode(' or ',$conditions),count($conditions));
        foreach ($conditions as $key=>$_) { $cache[$key] = null; }
        foreach ($data['rows'] as $row) {
            if (is_string($row['Ref_Key']) && is_string($row[$labelField]) && trim($row[$labelField]) !== '') {
                $key = strtolower($row['Ref_Key']);
                if (isset($keys[$key])) { $cache[$key] = $row[$labelField]; }
                if ($alias === 'products' && isset($keys[$key]) && is_string($row[$unitField] ?? null)
                    && preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/iD',$row[$unitField])) {
                    $this->productUnits[$key] = strtolower($row[$unitField]);
                }
            }
        }
        return array_filter(array_intersect_key($cache,$keys));
    }

    public function projectPurchaseProducts(array $refs): array
    {
        $empty='00000000-0000-0000-0000-000000000000';
        foreach ($refs as $ref) {
            if (!Report::isGuid($ref)) {
                $this->journal?->event('purchase_references','invalid_key',hrtime(true));
                throw new UpstreamError('response','1С');
            }
        }
        $refs=array_values(array_unique(array_map('strtolower',$refs)));
        if (count($refs)>self::PURCHASE_REPORT_MAX_ITEMS) {
            $this->purchasePageFailure('reference_budget',hrtime(true),count($refs),'Превышен технический предел '.self::PURCHASE_REPORT_MAX_ITEMS.' позиций полной расшифровки закупок. Укажите меньший период.');
        }
        $deadline=hrtime(true)+15000000000;
        $read=function(string $entity,array $keys,array $fields)use($deadline):array {
            $found=[];
            foreach (array_chunk($keys,18) as $batch) {
                if (hrtime(true)>$deadline) { throw new UpstreamError('timeout','1С'); }
                $predicates=array_map(fn(string $key):string=>'Ref_Key eq '.$this->literal($key,'guid'),$batch);
                $data=$this->fetchLookup(['entity'=>$entity],$fields,implode(' or ',$predicates),count($batch));
                if ($data['partial'] || $data['row_count']!==count($batch)) {
                    $this->journal?->event('purchase_references','incomplete_lookup',hrtime(true));
                    throw new UpstreamError('response','1С');
                }
                foreach ($data['rows'] as $row) {
                    $key=strtolower((string)$row['Ref_Key']);
                    if (!in_array($key,$batch,true) || isset($found[$key])
                        || !is_string($row['Description']) || trim($row['Description'])==='') {
                        throw new UpstreamError('response','1С');
                    }
                    $found[$key]=$row;
                }
            }
            return $found;
        };
        $products=$read('Catalog_Номенклатура',array_values(array_diff($refs,[$empty])),['Ref_Key','Description','ВидНоменклатуры_Key','БазоваяЕдиницаИзмерения_Key',
            'ЕдиницаХраненияОстатков_Key','IsFolder']);
        $indices=['ВидНоменклатуры_Key'=>[],'БазоваяЕдиницаИзмерения_Key'=>[],'ЕдиницаХраненияОстатков_Key'=>[]];
        foreach ($products as $product) {
            if ($product['IsFolder']!==false) { throw new UpstreamError('response','1С'); }
            foreach (array_keys($indices) as $field) {
                $key=$product[$field];
                if (!Report::isGuid($key)) { throw new UpstreamError('response','1С'); }
                if ($key!==$empty) { $indices[$field][strtolower($key)]=true; }
            }
        }
        $kinds=$read('Catalog_ВидыНоменклатуры',array_keys($indices['ВидНоменклатуры_Key']),['Ref_Key','Description']);
        $baseUnits=$read('Catalog_КлассификаторЕдиницИзмерения',array_keys($indices['БазоваяЕдиницаИзмерения_Key']),['Ref_Key','Description']);
        $stockUnits=$read('Catalog_ЕдиницыИзмерения',array_keys($indices['ЕдиницаХраненияОстатков_Key']),
            ['Ref_Key','Description','Коэффициент','Owner','Owner_Type']);
        $result=array_map(static function(array $product)use($kinds,$baseUnits,$stockUnits):array {
            $kindKey=strtolower($product['ВидНоменклатуры_Key']);
            $kind=$kinds[$kindKey]['Description']??null;
            $unit=$baseUnits[strtolower($product['БазоваяЕдиницаИзмерения_Key'])]['Description']??null;
            $stockUnit=$stockUnits[strtolower($product['ЕдиницаХраненияОстатков_Key'])]??[];
            $factor=($stockUnit['Owner_Type']??null)==='StandardODATA.Catalog_Номенклатура' &&
                strcasecmp((string)($stockUnit['Owner']??''),(string)$product['Ref_Key'])===0?$stockUnit['Коэффициент']:null;
            return ['name'=>Report::publicText($product['Description']),'kind'=>$kind===null?null:trim(Report::publicText($kind)),
                'kind_ref'=>$kindKey,'unit'=>$unit===null?null:Report::publicText($unit),'factor'=>$factor];
        },$products);
        // An empty 1C reference is a genuine register dimension, not an object to look up.
        // Keep its actual amount and VAT; never manufacture a product, kind or quantity.
        if (in_array($empty,$refs,true)) {
            $result[$empty]=['name'=>'Без номенклатуры','kind'=>null,'kind_ref'=>$empty,'unit'=>null,'factor'=>null,'empty_reference'=>true];
            $this->journal?->event('purchase_references','empty_key',hrtime(true));
        }
        return $result;
    }

    public function resolveProjectProductKind(string $name): array
    {
        $active='DeletionMark eq false and Description eq '.$this->literal($name,'string');
        $data=$this->lookupRows(['entity'=>'Catalog_ВидыНоменклатуры'],['Ref_Key','Description','DeletionMark'],$active,2);
        $matches=[];
        foreach ($data['rows'] as $row) {
            if ($row['DeletionMark']!==false || !Report::isGuid($row['Ref_Key']) || !is_string($row['Description'])
                || self::normalizedName($row['Description'],false)!==self::normalizedName($name,false)) {
                throw new UpstreamError('scope_mismatch','1С');
            }
            $matches[]=['name'=>$row['Description'],'ref_key'=>strtolower($row['Ref_Key'])];
        }
        return !$data['partial'] && count($matches)===1 ? ['status'=>'resolved','match'=>$matches[0]]
            : ['status'=>$matches===[]?'not_found':'ambiguous'];
    }

    public function methodology(string $alias, array $period = [], array $filters = [], array $fields = []): ?string
    {
        $source = $this->virtualSources[$alias] ?? null;
        if (!is_array($source)) {
            if ($alias==='settlement_movements') {
                return 'Суммы относятся к активным строкам управленческого регистра. Один документ может иметь несколько движений. Детализация по регистратору пока не сверена с отдельной выгрузкой типового отчёта.';
            }
            return str_starts_with((string)($this->sources[$alias]['entity'] ?? ''),'Document_')
                ? 'Это данные документов. Они не подтверждают обороты, оплату или исполнение по отчёту УПП.'
                : null;
        }
        $proof = $source['reconciliation'] ?? [];
        if (($proof['mode'] ?? '') === 'bounded_turnover' && $filters === [] &&
            ($period['start'] ?? '') === ($proof['start'] ?? null) &&
            ($period['end_inclusive'] ?? '') === ($proof['end'] ?? null) &&
            array_diff($fields,$proof['fields'] ?? []) === []) { return null; }
        $scope = $proof['organization_scope'] ?? null;
        $filter = $filters[0] ?? [];
        if (is_array($scope) && is_string($scope['ref_key'] ?? null) && count($filters) === 1 &&
            ($filter['field'] ?? '') === 'Организация_Key' && ($filter['op'] ?? '') === 'eq' &&
            is_string($filter['value'] ?? null) && strcasecmp($filter['value'],$scope['ref_key']) === 0 &&
            ($scope['period'] ?? null) === $period &&
            array_diff($fields,$scope['fields'] ?? []) === []) { return null; }
        if (($proof['mode'] ?? '') === 'sample_only') {
            return (string)($proof['sample_note'] ?? 'Методика сверена на контрольном примере.')
                .' Текущие числа получены из 1С. Сверка конкретных значений относится к контрольному срезу.';
        }
        if (in_array($proof['mode'] ?? '',['mismatch','source_only'],true)) {
            return (string)($proof['sample_note'] ?? 'Показатель расходится с контрольным отчётом УПП.');
        }
        if (($proof['mode'] ?? '') === 'bounded_turnover') {
            return 'Методика расчёта проверена на контрольном периоде. Числа этого среза получены из 1С.';
        }
        return 'Методика этого показателя ещё не подтверждена типовым отчётом УПП. Показаны данные регистра.';
    }

    public function aggregationCurrency(string $alias): ?string
    {
        return ($this->virtualSources[$alias]['aggregation_currency'] ?? null) === 'RUB' ? 'RUB' : null;
    }

    /** Additive monetary measures only; currency and field type must agree with the deployed profile.
     * Directional cash turnovers and quantities must use their own verified calculators.
     */
    public function moneyFields(string $alias): array
    {
        $approved = [
            'sales_by_org'=>['СтоимостьTurnover','НДСTurnover','СтоимостьБезСкидокTurnover'],
            'sales_by_customer'=>['СтоимостьTurnover','НДСTurnover'],
            'sales_by_project'=>['СтоимостьTurnover','НДСTurnover'],
            'sales_by_product'=>['СтоимостьTurnover','НДСTurnover','СтоимостьБезСкидокTurnover'],
            'sales_by_department'=>['СтоимостьTurnover','НДСTurnover','СтоимостьБезСкидокTurnover'],
            'purchases_by_supplier'=>['СтоимостьTurnover','НДСTurnover'],
            'purchases_by_org'=>['СтоимостьTurnover','НДСTurnover'],
            'purchases_by_project_product'=>['СтоимостьTurnover','НДСTurnover'],
            'cash_balance'=>['СуммаУпрBalance'],
        ];
        if ($this->aggregationCurrency($alias)!=='RUB') { return []; }
        return array_values(array_intersect($approved[$alias]??[],$this->numericFields($alias)));
    }

    /** Source-aware projection of a named scope, including the typed purchase project link. */
    public static function scopeField(string $role,string $fallback,array $definition): ?string
    {
        $allowed=isset($definition['function'])?array_keys($definition['filter_fields']??[]):($definition['filter_fields']??[]);
        if (in_array($fallback,$allowed,true)) { return $fallback; }
        if ($role==='projects' && in_array('Проект',$allowed,true)
            && ($definition['fields']['Проект_Type']??null)==='string') { return 'Проект'; }
        return null;
    }

    public static function fixedScopeFilters(string $alias): array
    {
        return match ($alias) {
            'payments_by_project'=>['ПриходРасход'=>'Расход'],
            'settlement_documents'=>['УпрУчет'=>true],
            default=>[],
        };
    }

    public function numericFields(string $alias): array
    {
        $fields = $this->virtualSources[$alias]['fields'] ?? $this->sources[$alias]['fields'] ?? [];
        return array_keys(array_filter($fields,static fn($kind)=>$kind==='number'));
    }

    public function addReferenceLabels(array $table,bool $documentCollection=false,bool $complete=false): array
    {
        $groups = [];
        $mapping = self::REFERENCE_SOURCES + match ($table['source'] ?? '') {
            'contracts'=>['Owner_Key'=>'counterparties'],
            'purchases_by_project','purchases_by_project_product'=>['Проект'=>'projects'],
            default=>[],
        };
        $input = $documentCollection || $complete ? $table['rows'] : array_slice($table['rows'],0,24);
        foreach ($input as $row) {
            foreach ($mapping as $field=>$alias) {
                $ref = $row[$field] ?? null;
                $reference = $this->referenceSource($alias);
                if ($reference === null || !is_string($ref)
                    || !preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/iD',$ref)
                    || $ref === '00000000-0000-0000-0000-000000000000') { continue; }
                $type = $row[$field.'_Type'] ?? '';
                if ($type !== '' && !str_ends_with((string)$type,'.'.$reference['entity'])
                    && $type !== $reference['entity']) { continue; }
                $groups[$alias][strtolower($ref)] = true;
            }
        }
        $labels = [];
        foreach (($complete?$groups:array_slice($groups,0,$documentCollection?9:7,true)) as $alias=>$refs) {
            $batches = $complete?max(1,(int)ceil(240/min(12,$this->cap))):($documentCollection && in_array($alias,['organizations','currencies'],true) ? 4 : 1);
            foreach (array_slice(array_chunk(array_keys($refs),min(12,$this->cap)),0,$batches) as $keys) {
                try { $labels[$alias] = ($labels[$alias] ?? []) + $this->resolveRefs($alias,$keys); }
                catch (\Exception) { break; /* Missing descriptions do not invalidate data. */ }
            }
        }
        $stockUnits = [];
        if (in_array($table['source'] ?? '',['warehouse_balance','warehouse_movement','warehouse_reserve','free_stock','stock_discrepancy','customer_order_period','supplier_order_period'],true)
            && isset($groups['products'])) {
            $unitIds = array_values(array_unique(array_filter(array_intersect_key($this->productUnits,$groups['products']),
                static fn($key)=>$key !== '00000000-0000-0000-0000-000000000000')));
            if ($unitIds !== []) {
                try {
                    foreach (array_chunk(array_slice($unitIds,0,$complete?240:min(12,$this->cap)),min(12,$this->cap)) as $batch) {
                        $stockUnits+=$this->resolveRefs('storage_units',$batch);
                    }
                }
                catch (\Exception) { /* Keep stock quantity without a guessed unit. */ }
            }
        }
        foreach ($table['rows'] as &$row) {
            if (in_array($table['source']??null,['purchases_by_project','purchases_by_project_product'],true)
                && ($row['Проект_Type'] ?? null)==='StandardODATA.Undefined') {
                $row['Проект_Название']='Без проекта';
            }
            foreach ($mapping as $field=>$alias) {
                $ref = $row[$field] ?? null;
                if (!is_string($ref) || !Report::isGuid($ref)) { continue; }
                if (!isset($labels[$alias][strtolower($ref)])) {
                    if ($complete && isset($groups[$alias][strtolower($ref)]) && !isset($row[$field.'_Название'])) {
                        $row[$field.'_Название']='Наименование не подтверждено';
                    }
                    continue;
                }
                $type = $row[$field.'_Type'] ?? '';
                $entity = $this->referenceSource($alias)['entity'];
                if ($type !== '' && !str_ends_with((string)$type,'.'.$entity)
                    && $type !== $entity) { continue; }
                $row[$field.'_Название'] = $labels[$alias][strtolower($ref)];
            }
            $product = $row['Номенклатура_Key'] ?? '';
            if (is_string($product)) {
                $unitId = $this->productUnits[strtolower($product)] ?? '';
                if (isset($stockUnits[$unitId])) { $row['ЕдиницаХранения_Название'] = $stockUnits[$unitId]; }
            }
        }
        unset($row);
        if (in_array($table['source']??null,['settlement_movements','settlement_documents'],true)) {
            $table = $this->addRecorderLabels($table);
        }
        if (($table['source']??null)==='cash_accounts') { $table=$this->maskCashAccounts($table); }
        return $table;
    }

    private function maskCashAccounts(array $table): array
    {
        $numbers=[];
        $keys=[];
        foreach ($table['rows'] as $row) {
            $key=$row['БанковскийСчетКасса'] ?? null;
            if (($row['БанковскийСчетКасса_Type'] ?? null)==='StandardODATA.Catalog_БанковскиеСчета' && Report::isGuid($key)) {
                $keys[strtolower($key)]=true;
            }
        }
        foreach (array_slice(array_chunk(array_keys($keys),12),0,4) as $page) {
            try {
                $terms=array_map(fn($id)=>'Ref_Key eq '.$this->literal($id,'guid'),$page);
                $data=$this->lookupRows(['entity'=>'Catalog_БанковскиеСчета'],['Ref_Key','НомерСчета'],implode(' or ',$terms),count($terms));
                foreach ($data['rows'] as $item) {
                    $digits=preg_replace('/\D/','',(string)$item['НомерСчета']) ?? '';
                    if (strlen($digits)>=4) { $numbers[strtolower($item['Ref_Key'])]=substr($digits,-4); }
                }
            } catch (\Exception) { break; }
        }
        $ordinals=[];
        foreach ($table['rows'] as &$row) {
            if (!array_key_exists('БанковскийСчетКасса',$row)) { continue; }
            $key=strtolower((string)$row['БанковскийСчетКасса']);
            if (!isset($ordinals[$key])) { $ordinals[$key]=count($ordinals)+1; }
            $type=match ($row['БанковскийСчетКасса_Type'] ?? null) {
                'StandardODATA.Catalog_БанковскиеСчета'=>'Банковский счёт',
                'StandardODATA.Catalog_Кассы'=>'Касса',
                default=>'Место хранения денежных средств',
            };
            $row['БанковскийСчетКасса_Название']=$type.' №'.$ordinals[$key].(isset($numbers[$key])?' · •••• '.$numbers[$key]:'');
        }
        unset($row);
        return $table;
    }

    private function addRecorderLabels(array $table): array
    {
        $movement = $table['source']==='settlement_movements';
        $reference = $movement?'Recorder':'ДокументРасчетовСКонтрагентом';
        $groups = [];
        foreach ($table['rows'] as $row) {
            $type = str_replace('StandardODATA.Document_','',(string)($row[$reference.'_Type'] ?? ''));
            if (isset(self::RECORDERS[$type]) && Report::isGuid($row[$reference] ?? null)) {
                $groups[$type][strtolower($row[$reference])] = true;
            }
        }
        $docs = [];
        $batches = 0;
        foreach (array_slice($groups,0,6,true) as $type=>$ids) {
            foreach (array_chunk(array_keys($ids),12) as $batch) {
                if (++$batches>7 || $this->lookupRequests>=12) { break 2; }
                try {
                    $terms = array_map(fn(string $key): string=>'Ref_Key eq '.$this->literal($key,'guid'),$batch);
                    $page = $this->lookupRows(['entity'=>'Document_'.$type],['Ref_Key','Number','Date'],implode(' or ',$terms),count($terms));
                    if (!$page['partial']) {
                        foreach ($page['rows'] as $doc) { $docs[$type][strtolower((string)$doc['Ref_Key'])] = $doc; }
                    }
                } catch (\Exception) { break; /* Other types can still resolve if this document source is unavailable. */ }
            }
        }
        $missing = false;
        foreach ($table['rows'] as &$row) {
            $type = str_replace('StandardODATA.Document_','',(string)($row[$reference.'_Type'] ?? ''));
            $row['ДокументВид'] = self::RECORDERS[$type] ?? 'Вид документа не расшифрован';
            $document = $docs[$type][strtolower((string)($row[$reference] ?? ''))] ?? null;
            $row['ДокументНомер'] = $document['Number'] ?? null;
            $row['ДокументДата'] = $document['Date'] ?? null;
            if ($movement) {
                $row['НаправлениеДвижения'] = match ($row['RecordType'] ?? null) {
                    'Receipt'=>'Приход','Expense'=>'Расход',default=>'Направление не расшифровано',
                };
            }
            $missing = $missing || $document===null;
            if ($movement) { unset($row['Recorder'],$row['Recorder_Type'],$row['RecordType'],$row['Active'],$row['LineNumber']); }
        }
        unset($row);
        if ($missing) {
            $table['methodology_note'] = trim(($table['methodology_note'] ?? '').' Для части строк номер или дата документа недоступны.');
        }
        return $table;
    }

    public function describeVirtual(): array
    {
        $out = [];
        foreach ($this->virtualSources as $alias => $source) {
            if (!is_string($alias) || !is_array($source) || !is_array($source['fields'] ?? null)) { continue; }
            $out[$alias] = [
                'description'=>$source['description'] ?? $alias,
                'function'=>$source['function'] ?? null,
                'dimensions'=>$source['dimensions'] ?? [],
                'fields'=>$source['fields'],
                'filter_fields'=>$source['filter_fields'] ?? [],
                'required_filters'=>$source['required_filters'] ?? [],
                'aggregation_currency'=>$this->aggregationCurrency($alias),
                'sum_fields'=>$this->moneyFields($alias),
                'fixed_filters'=>self::fixedScopeFilters($alias),
            ];
        }
        return $out;
    }

    /** One bounded record at most. Do not retain or show the sample. */
    public function probe(string $alias,\DateTimeImmutable $day): void
    {
        $source = $this->virtualSources[$alias] ?? $this->sources[$alias] ?? null;
        if (!is_array($source) || !is_array($source['fields'] ?? null)) { throw new UpstreamError('not_found','1С'); }
        $field = array_key_first($source['fields']);
        if (!is_string($field)) { throw new UpstreamError('not_found','1С'); }
        $date = $day->format('Y-m-d');
        if (isset($source['function'])) {
            $balance = $source['function']==='Balance';
            $test = $alias==='settlement_documents' ? [['field'=>'УпрУчет','op'=>'eq','value'=>true]] : [];
            $this->readVirtual($alias,[$field],$test,$balance?'':$date,$date,1);
            return;
        }
        $filter = '';
        if ($alias==='settlement_movements') {
            $edge = $this->literal($date.'T00:00:00','date');
            $filter = "Active eq true and Period ge $edge and Period lt $edge";
        }
        $options = ['$format'=>'json','$select'=>self::identifier($field),'$top'=>1];
        if ($filter!=='') { $options['$filter']=$filter; }
        $url=$this->base.'/'.rawurlencode(self::identifier($source['entity'])).'?'.http_build_query($options,'','&',PHP_QUERY_RFC3986);
        $this->fetchRows($url,[$field],1);
    }

    /** 1C OData v3 virtual tables; only locally predefined non-side-effecting functions. */
    public function readVirtual(string $alias, array $fields, array $filters, string $start, string $end, int $limit = 50,?\DateTimeImmutable $snapshot=null): array
    {
        $started=hrtime(true);
        $this->verifyReportScope($filters);
        $s = $this->virtualSources[$alias] ?? null;
        if (!is_array($s) || !is_array($s['fields'] ?? null) || !is_array($s['filter_fields'] ?? null)
            || !is_array($s['dimensions'] ?? null)) { throw new \InvalidArgumentException('Виртуальный источник не разрешён'); }
        $entity = self::identifier((string)($s['entity'] ?? ''));
        $fn = $s['function'] ?? '';
        if (!str_starts_with($entity,'AccumulationRegister_') || !in_array($fn,['Balance','Turnovers','BalanceAndTurnovers'],true)) {
            throw new \InvalidArgumentException('Функция регистра не разрешена');
        }
        $typedProject=in_array($alias,['purchases_by_project','purchases_by_project_product'],true);
        if ($typedProject) {
            $fields=array_values(array_unique([...$fields,'Организация_Key','Проект','Проект_Type']));
        }
        if ($alias==='purchases_by_project_product' && !in_array('Номенклатура_Key',$fields,true)) {
            $fields[]='Номенклатура_Key';
        }
        if ($alias==='payments_by_project') {
            $directions=array_values(array_filter($filters,static fn(mixed $filter):bool=>is_array($filter)
                && ($filter['field']??null)==='ПриходРасход'));
            if (count($directions)!==1 || ($directions[0]['op']??null)!=='eq' || ($directions[0]['value']??null)!=='Расход') {
                throw new \InvalidArgumentException('Для платежей требуется отбор только исходящих движений.');
            }
            $fields=array_values(array_unique([...$fields,'Организация_Key','Проект_Key','ПриходРасход']));
        }
        if ($limit < 1 || $limit > $this->cap || count($fields) < 1 || count($fields) > 24 ||
            count($filters) > 12 || count($s['dimensions']) > 12 || $s['dimensions'] === []) {
            throw new \InvalidArgumentException('Недопустимый объём виртуального запроса');
        }
        foreach ($fields as $f) {
            if (!is_string($f) || !array_key_exists($f,$s['fields'])) { throw new \InvalidArgumentException('Поле не разрешено'); }
            self::identifier($f);
        }
        $date = static function(string $value): \DateTimeImmutable {
            $d = \DateTimeImmutable::createFromFormat('!Y-m-d',$value, new \DateTimeZone('UTC'));
            if (!$d || $d->format('Y-m-d') !== $value || (int)$d->format('Y') < 2000) {
                throw new \InvalidArgumentException('Укажи реальную дату YYYY-MM-DD');
            }
            return $d;
        };
        $last = $date($end);
        $args = [];
        if ($snapshot!==null && ($fn!=='Balance' || $snapshot->format('Y-m-d')!==$end)) {
            throw new \InvalidArgumentException('Момент среза допустим только для остатка на его дату.');
        }
        if ($fn === 'Balance') {
            if ($start !== '') { throw new \InvalidArgumentException('Для остатка задай только end: дата на начало дня'); }
            $moment=$snapshot?->format('Y-m-d\TH:i:s');
            $args['Period'] = $this->literal($moment ?? $end.'T00:00:00','date');
            $period = $moment===null ? ['as_of_start_of_day'=>$end] : ['as_of_moment'=>$moment];
        } else {
            $first = $date($start);
            if ($alias==='payments_by_project' && $first<=$last && $first->diff($last)->days>365
                && $first->diff($last)->days<=730 && $this->aggregationCurrency($alias)==='RUB') {
                return $this->projectPaymentYears($fields,$filters,$first,$last,$limit);
            }
            if ($first > $last || $first->diff($last)->days > 365) { throw new \InvalidArgumentException('Период должен быть не более 366 дней'); }
            $args['StartPeriod'] = $this->literal($start.'T00:00:00','date');
            $args['EndPeriod'] = $this->literal($end.'T23:59:59','date');
            $period = ['start'=>$start,'end_inclusive'=>$end];
        }
        $dims = array_map(fn($f)=>self::identifier((string)$f),$s['dimensions']);
        $args['Dimensions'] = $this->literal(implode(',',$dims),'string');
        $parts = []; $seen = [];
        $kindFilter = null;
        foreach ($filters as $filter) {
            $field = is_array($filter) ? ($filter['field'] ?? '') : '';
            if (!is_array($filter) || !is_string($field) || !array_key_exists($field,$s['filter_fields']) ||
                ($filter['op'] ?? '') !== 'eq' || !array_key_exists('value',$filter)) {
                throw new \InvalidArgumentException('В виртуальных отчётах допустим только разрешённый отбор eq');
            }
            if ($alias==='purchases_by_project_product' && $field==='ВидНоменклатуры_Key') {
                if ($kindFilter!==null) { throw new \InvalidArgumentException('Укажите один вид номенклатуры.'); }
                $kindFilter='Номенклатура/ВидНоменклатуры_Key eq '.$this->literal($filter['value'],'guid');
                $seen[$field]=true;
                continue;
            }
            $value = $typedProject && $field==='Проект'
                ? 'cast('.$this->literal($filter['value'],'guid').', '.$this->literal(self::PURCHASE_PROJECT_TYPE,'string').')'
                : $this->literal($filter['value'],$s['filter_fields'][$field]);
            $parts[] = self::identifier($field).' eq '.$value;
            $seen[$field] = true;
        }
        foreach ($s['required_filters'] ?? [] as $field) {
            if (!isset($seen[$field])) { throw new \InvalidArgumentException('Обязательный отбор: '.$field); }
        }
        if ($parts !== []) { $args['Condition'] = $this->literal(implode(' and ',$parts),'string'); }
        // The UPP publication accepts named function arguments in the query string.
        // Date arguments in path parentheses return HTML 400 on this publication.
        $query = $args + ['$format'=>'json','$select'=>implode(',',array_unique($fields)),'$top'=>$limit+1];
        if ($kindFilter!==null) { $query['$filter']=$kindFilter; }
        $path=$this->base.'/'.rawurlencode($entity).'/'.$fn.'?';
        if ($alias==='purchases_by_project_product' && $this->projectPurchaseKinds!==[]) {
            if ($kindFilter!==null) { throw new \InvalidArgumentException('Уточните один отбор: категорию материалов или вид номенклатуры.'); }
            $result=$this->projectPurchaseKindPages($path,$query,$fields,min(60,$limit));
        } else {
            $result=$alias==='purchases_by_project_product'
            ? $this->projectPurchasePages($path,$query,$fields,min(60,$limit))
            : $this->fetchRows($path.http_build_query($query,'','&',PHP_QUERY_RFC3986),$fields,$limit);
        }
        $this->verifyScopedRows($result['rows']);
        if ($alias==='payments_by_project') {
            $selected=array_column($filters,'value','field');
            foreach ($result['rows'] as $row) {
                foreach (['Организация_Key','Проект_Key','ПриходРасход'] as $field) {
                    if ($row[$field]!==$selected[$field]) { throw new UpstreamError('scope_mismatch','1С'); }
                }
            }
        }
        if ($typedProject) {
            $scope=array_column($filters,'value','field');
            foreach ($result['rows'] as $row) {
                $type=$row['Проект_Type'];
                $catalog=$type==='StandardODATA.'.self::PURCHASE_PROJECT_TYPE && Report::isGuid($row['Проект']);
                if (strcasecmp((string)$row['Организация_Key'],(string)$scope['Организация_Key'])!==0
                    || (isset($scope['Проект']) && (!$catalog || strcasecmp((string)$row['Проект'],$scope['Проект'])!==0))) {
                    throw new UpstreamError('scope_mismatch','1С');
                }
                if (!$catalog && $type!=='StandardODATA.Undefined') {
                    throw new \InvalidArgumentException('Тип проектной аналитики в закупках пока не поддерживается. Укажите проект из справочника.');
                }
            }
        }
        $this->journal?->event('odata_result','ok',$started,null,['alias'=>$alias,'rows'=>$result['row_count'],
            'partial'=>$result['partial'],'filter_fields'=>array_column($filters,'field')]);
        return ['source'=>$alias,'filters'=>['period'=>$period,'conditions'=>$filters],'period'=>$period,
            'function'=>$fn,'dimensions'=>$dims,'skip'=>0]+$result;
    }

    private function projectPaymentYears(array $fields,array $filters,\DateTimeImmutable $first,
        \DateTimeImmutable $last,int $limit): array
    {
        $start=$first->format('Y-m-d');
        $end=$last->format('Y-m-d');
        $segments=[[$start,$first->modify('+365 days')->format('Y-m-d')],[$first->modify('+366 days')->format('Y-m-d'),$end]];
        $rows=[];
        foreach ($segments as [$from,$to]) {
            $part=$this->readVirtual('payments_by_project',$fields,$filters,$from,$to,$limit);
            if ($part['partial'] || $part['row_count']>1) { throw new UpstreamError('response','1С'); }
            if ($part['rows']===[]) { continue; }
            $row=$part['rows'][0];
            $amount=$row['СуммаУпрTurnover']??null;
            if ((!is_string($amount) && !is_int($amount)) || !preg_match('/^-?\d{1,15}(?:\.\d{1,6})?$/D',(string)$amount)) {
                throw new UpstreamError('response','1С');
            }
            if ($rows!==[]) { $row['СуммаУпрTurnover']=bcadd((string)$rows[0]['СуммаУпрTurnover'],(string)$amount,6); }
            $rows=[$row];
        }
        $period=['start'=>$start,'end_inclusive'=>$end];
        return array_replace($part,['rows'=>$rows,'row_count'=>count($rows),'period'=>$period,
            'filters'=>['period'=>$period,'conditions'=>$filters]]);
    }

    /** Diagnostic codes/counts only: never store business rows, GUIDs or filters. */
    private function purchasePageFailure(string $code,int $started,int $count,string $message): never
    {
        $this->journal?->event('purchase_pages',$code,$started,null,
            ['alias'=>'purchases_by_project_product','rows'=>$count,'partial'=>true]);
        throw new \InvalidArgumentException($message);
    }

    private function projectPurchaseKindPages(string $path,array $query,array $fields,int $size): array
    {
        $rows=[];
        $started=hrtime(true);
        $deadline=$started+15000000000;
        // Keep percent-encoded virtual-table queries within the IIS query-string limit.
        foreach (array_chunk($this->projectPurchaseKinds,3) as $keys) {
            $terms=array_map(fn(string $key):string=>'Номенклатура/ВидНоменклатуры_Key eq '.$this->literal($key,'guid'),$keys);
            $query['$filter']='('.implode(' or ',$terms).')';
            $batch=$this->projectPurchasePages($path,$query,$fields,$size,$deadline);
            foreach ($batch['rows'] as $row) {
                $key=strtolower($row['Номенклатура_Key']);
                if (isset($rows[$key])) {
                    $this->purchasePageFailure('duplicate_items',$started,count($rows),'Не удалось подтвердить полный перечень номенклатуры без повторов.');
                }
                if (count($rows)>=self::PURCHASE_REPORT_MAX_ITEMS) {
                    $this->purchasePageFailure('row_budget',$started,count($rows)+1,'Превышен технический предел '.self::PURCHASE_REPORT_MAX_ITEMS.' позиций полного отчёта закупок. Укажите меньший период.');
                }
                $rows[$key]=$row;
            }
        }
        ksort($rows);
        return ['rows'=>array_values($rows),'partial'=>false,'row_count'=>count($rows)];
    }

    private function projectPurchasePages(string $path,array $query,array $fields,int $size,?int $deadline=null): array
    {
        $query['$orderby']='Номенклатура_Key asc';
        $query['$top']=$size+1;
        $started=hrtime(true);
        $deadline??=$started+15000000000;
        $read=function(array $args,string $stage,int $count)use($path,$fields,$size,$deadline,$started):array {
            if (hrtime(true)>$deadline) {
                $this->journal?->event('purchase_pages','timeout',$started,null,
                    ['alias'=>'purchases_by_project_product','rows'=>$count,'partial'=>true]);
                throw new UpstreamError('timeout','1С');
            }
            try { $page=$this->fetchRows($path.http_build_query($args,'','&',PHP_QUERY_RFC3986),$fields,$size); }
            catch (UpstreamError $e) {
                $this->journal?->event('purchase_pages',$e->reason,$started,null,
                    ['alias'=>'purchases_by_project_product','rows'=>$count,'partial'=>true]);
                throw $e;
            }
            $this->journal?->event('purchase_page',$stage,$started,null,
                ['alias'=>'purchases_by_project_product','rows'=>$page['row_count'],'partial'=>$page['partial']]);
            return $page;
        };
        $first=$read($query,'read',0);
        $rows=$first['rows'];
        $page=$first;
        while ($page['partial']) {
            if ($size<2 || $page['row_count']!==$size) {
                $this->purchasePageFailure('incomplete_page',$started,count($rows),'Детализация закупок требует полной выборки по проекту и организации. 1С вернула неполную страницу.');
            }
            if (count($rows)>=self::PURCHASE_REPORT_MAX_ITEMS) {
                $this->purchasePageFailure('row_budget',$started,count($rows),'Превышен технический предел '.self::PURCHASE_REPORT_MAX_ITEMS.' позиций полного отчёта закупок. Укажите меньший период.');
            }
            $next=$query+['$skip'=>count($rows)-1];
            $page=$read($next,'read',count($rows));
            if (count($page['rows'])<2 || $page['rows'][0]!==$rows[array_key_last($rows)]) {
                $this->purchasePageFailure('overlap_mismatch',$started,count($rows),'Данные закупок изменились между страницами. Повторите отчёт.');
            }
            array_push($rows,...array_slice($page['rows'],1));
            if (count($rows)>self::PURCHASE_REPORT_MAX_ITEMS) {
                $this->purchasePageFailure('row_budget',$started,count($rows),'Превышен технический предел '.self::PURCHASE_REPORT_MAX_ITEMS.' позиций полного отчёта закупок. Укажите меньший период.');
            }
        }
        $keys=[];
        foreach ($rows as $row) {
            $key=$row['Номенклатура_Key']??null;
            if (!Report::isGuid($key)) {
                $this->purchasePageFailure('invalid_item_key',$started,count($rows),'1С вернула некорректную ссылку номенклатуры.');
            }
            $key=strtolower($key);
            if (isset($keys[$key])) {
                $this->purchasePageFailure('duplicate_items',$started,count($rows),'Не удалось подтвердить полный перечень номенклатуры без повторов.');
            }
            $keys[$key]=true;
        }
        if (count($rows)>count($first['rows'])) {
            $check=$read($query,'recheck',count($rows));
            if ($check!==$first) {
                $this->purchasePageFailure('first_page_changed',$started,count($rows),'Данные закупок изменились между страницами. Повторите отчёт.');
            }
        }
        return ['rows'=>$rows,'partial'=>false,'row_count'=>count($rows)];
    }

    private function source(string $alias): array
    {
        $s = $this->sources[$alias] ?? null;
        if (!is_array($s) || !is_array($s['fields'] ?? null)) {
            throw new \InvalidArgumentException('Источник не разрешён');
        }
        return $s;
    }

    public function findProductionOrder(string $number,string $organization,?string $date=null): ?array
    {
        $filters=[['field'=>'Организация_Key','op'=>'eq','value'=>$organization]];
        $this->verifyReportScope($filters);
        $condition='Организация_Key eq '.$this->literal($organization,'guid').' and Number eq '.$this->literal($number,'string')
            .' and DeletionMark eq false and Posted eq true';
        $fields=['Ref_Key','Number','Организация_Key','DeletionMark','Posted'];
        if ($date!==null) {
            $first=\DateTimeImmutable::createFromFormat('!Y-m-d',$date);
            if (!$first || $first->format('Y-m-d')!==$date) { throw new \InvalidArgumentException('Уточните дату производственного заказа.'); }
            $condition.=' and Date ge '.$this->literal($date.'T00:00:00','date')
                .' and Date lt '.$this->literal($first->modify('+1 day')->format('Y-m-d').'T00:00:00','date');
            $fields[]='Date';
        }
        $result=$this->lookupRows($this->source('production_orders'),$fields,
            $condition,2);
        foreach ($result['rows'] as $row) {
            if (!Report::isGuid($row['Ref_Key']) || $row['Number']!==$number || $row['Организация_Key']!==$organization
                || $row['DeletionMark']!==false || $row['Posted']!==true
                || ($date!==null && substr((string)$row['Date'],0,10)!==$date)) { throw new UpstreamError('scope_mismatch','1С'); }
        }
        if ($result['partial'] || $result['row_count']>1) {
            throw new \InvalidArgumentException('Найдено несколько заказов с этим номером. Укажите номер и дату заказа.');
        }
        if ($result['rows']===[]) { return null; }
        $row=$result['rows'][0];
        return ['ref_key'=>$row['Ref_Key'],'name'=>$row['Number'].($date===null?'':' от '.$date)];
    }

    public function shiftDocumentRows(string $document,string $part,callable $guard): array
    {
        $suffix=match ($part) {
            'products'=>'Продукция','materials'=>'Материалы',
            default=>throw new \InvalidArgumentException('Раздел сменного отчёта не разрешён.'),
        };
        $entity='Document_ОтчетПроизводстваЗаСмену_'.$suffix;
        $fields=['Ref_Key','LineNumber','Номенклатура_Key','ЕдиницаИзмерения_Key','Количество','Коэффициент'];
        if ($part==='products') { $fields[]='Продукция_Key'; }
        return $this->documentPartRows($entity,$document,$fields,['Количество','Коэффициент'],null,$guard);
    }

    public function tradeDocumentRows(string $source,string $document,string $part,?string $product,callable $guard): array
    {
        $entity=match ($source) {
            'purchase_receipt'=>'Document_ПоступлениеТоваровУслуг',
            'sales_shipment'=>'Document_РеализацияТоваровУслуг',
            default=>throw new \InvalidArgumentException('Тип хозяйственного документа не разрешён.'),
        };
        if (($this->sources[$source]['entity']??null)!==$entity) {
            throw new \InvalidArgumentException('Источник хозяйственного документа недоступен.');
        }
        $suffix=match ($part) {
            'goods'=>'Товары','services'=>'Услуги',
            default=>throw new \InvalidArgumentException('Раздел документа не разрешён.'),
        };
        $numeric=['Количество','Цена','Сумма','СуммаНДС'];
        $fields=['Ref_Key','LineNumber','Номенклатура_Key','СтавкаНДС',...$numeric];
        if ($part==='goods') {
            array_push($fields,'ЕдиницаИзмерения_Key','ХарактеристикаНоменклатуры_Key');
            if ($source==='purchase_receipt') {
                $fields[]='Коэффициент';
                $numeric[]='Коэффициент';
            }
        }
        return $this->documentPartRows($entity.'_'.$suffix,$document,$fields,$numeric,$product,$guard);
    }

    private function documentPartRows(string $entity,string $document,array $fields,array $numeric,?string $product,callable $guard): array
    {
        $condition='Ref_Key eq '.$this->literal($document,'guid');
        if ($product!==null) { $condition.=' and Номенклатура_Key eq '.$this->literal($product,'guid'); }
        $all=[];
        $last=0;
        $overlap=null;
        $size=min($this->cap,64);
        for ($offset=0;$offset<256;$offset+=$size) {
            $guard();
            $query=['$format'=>'json','$select'=>implode(',',$fields),'$filter'=>$condition,'$orderby'=>'LineNumber asc',
                '$top'=>$size+1,'$skip'=>$offset];
            $path=$this->base.'/'.rawurlencode($entity).'?'.http_build_query($query,'','&',PHP_QUERY_RFC3986);
            $page=$this->fetchRows($path,$fields,$size+1);
            if ($page['partial'] || ($overlap!==null && ($page['rows'][0]??null)!==$overlap)) {
                throw new \InvalidArgumentException('Состав страниц документа изменился.');
            }
            $overlap=$page['rows'][$size]??null;
            foreach (array_slice($page['rows'],0,$size) as $entry) {
                $line=(int)$entry['LineNumber'];
                if ($entry['Ref_Key']!==$document || !preg_match('/^[1-9]\d{0,8}$/D',(string)$entry['LineNumber']) || $line<=$last
                    || ($product!==null && $entry['Номенклатура_Key']!==$product)) {
                    throw new UpstreamError('scope_mismatch','1С');
                }
                foreach ($numeric as $field) {
                    if (!is_numeric($entry[$field])) { throw new UpstreamError('response','1С'); }
                }
                $last=$line;
                $all[]=$entry;
            }
            if (count($all)>256) { break; }
            if ($overlap===null) { return $all; }
        }
        throw new \InvalidArgumentException('Не удалось получить полный раздел документа в пределах 256 строк.');
    }

    public function readOrderReceiptComparison(string $order,string $organization,string $product,array $period,callable $guard): array
    {
        $type='Document_ЗаказНаПроизводство';
        $shift='Document_ОтчетПроизводстваЗаСмену';
        $orderGuid=$this->literal($order,'guid');
        $productGuid=$this->literal($product,'guid');
        $dateTerms=fn(string $field):string=>$field.' ge '.$this->literal($period[0].'T00:00:00','date')
            .' and '.$field.' le '.$this->literal($period[1].'T23:59:59','date');
        $item=$this->readProductionEvidence('Catalog_Номенклатура',['Ref_Key','ЕдиницаХраненияОстатков_Key'],
            'Ref_Key eq '.$productGuid,1);
        $unit=$item[0]['ЕдиницаХраненияОстатков_Key']??null;
        $empty='00000000-0000-0000-0000-000000000000';
        if (($item[0]['Ref_Key']??null)!==$product || !Report::isGuid($unit) || $unit===$empty) {
            throw new \InvalidArgumentException('Единица хранения номенклатуры не подтверждена.');
        }
        $measures=['Количество','Коэффициент','ЕдиницаИзмерения_Key'];
        $planning=$this->readProductionEvidence($type.'_Продукция',['Ref_Key','LineNumber','Номенклатура_Key',...$measures],
            'Ref_Key eq '.$orderGuid.' and Номенклатура_Key eq '.$productGuid);
        $planAmount=null;
        $planLines=[];
        foreach ($planning as $row) {
            $number=(string)$row['LineNumber'];
            if ($row['Ref_Key']!==$order || $row['Номенклатура_Key']!==$product || isset($planLines[$number])) { throw new UpstreamError('scope_mismatch','1С'); }
            $planLines[$number]=true;
            $planAmount=bcadd($planAmount??'0',self::productionQuantity($row,$unit),6);
        }
        $reference='cast('.$orderGuid.','.$this->literal($type,'string').')';
        $productFilter='(Продукция_Key eq '.$productGuid.' or Номенклатура_Key eq '.$productGuid.')';
        $fields=['Ref_Key','LineNumber','Продукция_Key','Номенклатура_Key','Заказ','Заказ_Type','ЗаказВыпуска','ЗаказВыпуска_Type',...$measures];
        $linked=$this->readProductionEvidence($shift.'_Продукция',$fields,
            '(Заказ eq '.$reference.' or ЗаказВыпуска eq '.$reference.') and '.$productFilter);
        $byDocument=[];
        foreach ($linked as $row) {
            $ref=$row['Ref_Key'];
            $number=(string)$row['LineNumber'];
            if (!Report::isGuid($ref) || !in_array($order,self::orderLinks($row),true)
                || self::productionRowProduct($row)!==$product || isset($byDocument[$ref][$number])) {
                throw new UpstreamError('scope_mismatch','1С');
            }
            $byDocument[$ref][$number]=$row;
        }
        $rows=[];
        $receiptAmount=null;
        $deadline=hrtime(true)+15000000000;
        foreach ($byDocument as $ref=>$lines) {
            $guard();
            if (hrtime(true)>$deadline || count($rows)>=8) {
                throw new \InvalidArgumentException('Достигнут предел проверки связанных сменных отчётов. Уточните период прихода.');
            }
            $docGuid=$this->literal($ref,'guid');
            $header=$this->readProductionEvidence($shift,['Ref_Key','Number','Date','Организация_Key','Posted','DeletionMark'],
                'Ref_Key eq '.$docGuid.' and Организация_Key eq '.$this->literal($organization,'guid')
                .' and Posted eq true and DeletionMark eq false and '.$dateTerms('Date'),1);
            if ($header===[]) { continue; }
            $doc=$header[0];
            if ($doc['Ref_Key']!==$ref || $doc['Организация_Key']!==$organization || $doc['Posted']!==true || $doc['DeletionMark']!==false
                || substr((string)$doc['Date'],0,10)<$period[0] || substr((string)$doc['Date'],0,10)>$period[1]) {
                throw new UpstreamError('scope_mismatch','1С');
            }
            $positions=$this->readProductionEvidence($shift.'_Продукция',$fields,'Ref_Key eq '.$docGuid.' and '.$productFilter);
            $total='0';
            $seen=[];
            foreach ($positions as $row) {
                $number=(string)$row['LineNumber'];
                if ($row['Ref_Key']!==$ref || self::productionRowProduct($row)!==$product
                    || self::orderLinks($row)!==[$order] || ($lines[$number]??null)!==$row || isset($seen[$number])) {
                    throw new \InvalidArgumentException('Приход изделия нельзя однозначно отнести к указанному производственному заказу.');
                }
                $seen[$number]=true;
                $total=bcadd($total,self::productionQuantity($row,$unit),6);
            }
            if (count($seen)!==count($lines)) { throw new UpstreamError('scope_mismatch','1С'); }
            $recorder='Recorder eq cast('.$docGuid.','.$this->literal($shift,'string').')';
            $receipts=$this->readProductionEvidence('AccumulationRegister_ТоварыНаСкладах_RecordType',
                ['Recorder','Recorder_Type','Period','LineNumber','RecordType','Active','Номенклатура_Key','Количество'],
                $recorder.' and Номенклатура_Key eq '.$productGuid." and Active eq true and RecordType eq 'Receipt' and ".$dateTerms('Period'));
            $confirmed='0';
            $seen=[];
            foreach ($receipts as $row) {
                $number=(string)$row['LineNumber'];
                if ($row['Recorder']!==$ref || $row['Recorder_Type']!=='StandardODATA.'.$shift || $row['Номенклатура_Key']!==$product
                    || $row['RecordType']!=='Receipt' || $row['Active']!==true || isset($seen[$number])
                    || substr((string)$row['Period'],0,10)<$period[0] || substr((string)$row['Period'],0,10)>$period[1]) {
                    throw new UpstreamError('scope_mismatch','1С');
                }
                $seen[$number]=true;
                $confirmed=bcadd($confirmed,self::productionQuantity($row),6);
            }
            if ($receipts===[] || bccomp($total,$confirmed,6)!==0) {
                throw new \InvalidArgumentException('Количество в сменном отчёте не совпало с подтверждённым складским приходом.');
            }
            $receiptAmount=bcadd($receiptAmount??'0',$confirmed,6);
            $rows[]=['Number'=>$doc['Number'],'Date'=>substr((string)$doc['Date'],0,10),'КоличествоReceipt'=>$confirmed];
        }
        return ['plan'=>$planAmount,'receipt'=>$receiptAmount,'documents'=>$rows,'unit'=>$unit];
    }

    private function readProductionEvidence(string $entity,array $fields,string $condition,int $limit=24): array
    {
        $limit=min($limit,$this->cap);
        $args=['$format'=>'json','$select'=>implode(',',$fields),'$filter'=>$condition,'$top'=>$limit+1];
        $url=$this->base.'/'.rawurlencode($entity).'?'.http_build_query($args,'','&',PHP_QUERY_RFC3986);
        $response=$this->fetchRows($url,$fields,$limit);
        if ($response['partial']) { throw new \InvalidArgumentException('В пределах лимита 1С не вернула полный набор связанных производственных строк.'); }
        return $response['rows'];
    }

    private static function orderLinks(array $row): array
    {
        $keys=[];
        foreach (['Заказ','ЗаказВыпуска'] as $field) {
            if ($row[$field.'_Type']==='StandardODATA.Document_ЗаказНаПроизводство' && Report::isGuid($row[$field])
                && $row[$field]!=='00000000-0000-0000-0000-000000000000') { $keys[$row[$field]]=true; }
        }
        return array_keys($keys);
    }

    private static function productionRowProduct(array $row): string
    {
        $key=$row['Продукция_Key'];
        return Report::isGuid($key) && $key!=='00000000-0000-0000-0000-000000000000'?$key:(string)$row['Номенклатура_Key'];
    }

    private static function productionQuantity(array $row,?string $unit=null): string
    {
        $value=(string)$row['Количество'];
        if (!preg_match('/^\d{1,15}(?:\.\d{1,6})?$/D',$value)) { throw new UpstreamError('response','1С'); }
        if ($unit!==null && ($row['ЕдиницаИзмерения_Key']!==$unit
            || !preg_match('/^1(?:\.0+)?$/D',(string)$row['Коэффициент']))) {
            throw new \InvalidArgumentException('Единицы заказа, сменного отчёта и склада не сопоставлены.');
        }
        return $value;
    }

    private function literal(mixed $value, string $type,int $maxStringBytes=512): string
    {
        if ($type === 'string' && is_string($value) && strlen($value) <= $maxStringBytes && !preg_match('/[\x00-\x1f]/', $value)) {
            return "'" . str_replace("'", "''", $value) . "'";
        }
        if ($type === 'guid' && is_string($value) && preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/iD', $value)) {
            return "guid'" . strtolower($value) . "'";
        }
        if ($type === 'date' && is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}$/D', $value)) {
            $dt = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s', $value);
            if ($dt && $dt->format('Y-m-d\TH:i:s') === $value) { return "datetime'" . $value . "'"; }
        }
        if ($type === 'number' && (is_int($value) || is_string($value)) &&
            preg_match('/^-?\d{1,15}(?:\.\d{1,6})?$/D', (string)$value)) {
            return (string)$value;
        }
        if ($type === 'bool' && is_bool($value)) { return $value ? 'true' : 'false'; }
        throw new \InvalidArgumentException('Недопустимый тип значения фильтра');
    }

    public static function orderDateFields(string $alias): array
    {
        return match ($alias) {
            'customer_order_documents'=>['ДатаОтгрузки','ДатаОплаты','ДатаЗакрытияЗаказа'],
            'supplier_order_documents'=>['ДатаПоступления','ДатаОплаты'],
            default=>[],
        };
    }

    public function read(string $alias, array $fields, array $filters, int $limit = 50, int $skip = 0): array
    {
        $this->verifyReportScope($filters);
        $started=hrtime(true);
        $s = $this->source($alias);
        if ($fields === [] || count($fields) > 24 || count($filters) > 16 || $skip < 0 || $skip > 10000
            || $limit < 1 || $limit > $this->cap) { throw new \InvalidArgumentException('Недопустимый объём запроса'); }
        foreach ($fields as $f) {
            if (!is_string($f) || !array_key_exists($f, $s['fields'])) { throw new \InvalidArgumentException('Поле не разрешено'); }
            self::identifier($f);
        }
        if ($alias==='settlement_movements') {
            $range = array_column(array_filter($filters,static fn($f)=>is_array($f) && ($f['field'] ?? '')==='Period'),'value','op');
            $scope = array_filter($filters,static fn($f)=>is_array($f) && ($f['op'] ?? '')==='eq'
                && in_array($f['field'] ?? '',['Организация_Key','Контрагент_Key','ДоговорКонтрагента_Key'],true));
            if (!isset($range['ge'],$range['le']) || $scope===[] || !in_array(['field'=>'Active','op'=>'eq','value'=>true],$filters,true)
                || !is_string($range['ge']) || !is_string($range['le'])
                || $range['ge']>$range['le'] || $limit>60
                || (new \DateTimeImmutable($range['ge']))->diff(new \DateTimeImmutable($range['le']))->days>366) {
                throw new \InvalidArgumentException('Для движений укажите период до года и отбор по организации, контрагенту или договору.');
            }
        }
        $documentDateField=null;
        $range=null;
        if (($s['document_collection'] ?? false)===true) {
            $ranges=[];
            $dateFields=['Date',...self::orderDateFields($alias)];
            foreach ($filters as $filter) {
                if (is_array($filter) && in_array($filter['field'] ?? '',$dateFields,true)
                    && in_array($filter['op'] ?? '',['ge','le'],true)) {
                    $ranges[$filter['field']][$filter['op']]=$filter['value'] ?? null;
                }
            }
            $range=count($ranges)===1?reset($ranges):null;
            $documentDateField=count($ranges)===1?array_key_first($ranges):null;
            if (!isset($range['ge'],$range['le']) || !is_string($range['ge']) || !is_string($range['le']) || $range['ge']>$range['le'] ||
                !in_array(['field'=>'DeletionMark','op'=>'eq','value'=>false],$filters,true)) {
                throw new \InvalidArgumentException('Для чтения списка документов нужны обе границы по одному полю даты и отбор по неудалённым документам.');
            }
        }
        $parts = []; $seen = [];
        foreach ($filters as $filter) {
            if (!is_array($filter)) { throw new \InvalidArgumentException('Некорректный фильтр'); }
            $name = $filter['field'] ?? '';
            $op = $filter['op'] ?? '';
            if ($name==='warehouse_any' && $op==='eq' && isset($filter['value']) && ($s['document_collection'] ?? false)===true
                && isset($s['fields']['СкладОтправитель_Key'],$s['fields']['СкладПолучатель_Key'])) {
                $warehouse = $this->literal($filter['value'],'guid');
                $parts[] = '(СкладОтправитель_Key eq '.$warehouse.' or СкладПолучатель_Key eq '.$warehouse.')';
                continue;
            }
            if (!is_string($name) || !array_key_exists($name, $s['fields'])
                || !in_array($name, $s['filter_fields'] ?? [], true)
                || !in_array($op, ['eq','ne','gt','ge','lt','le'], true)
                || !array_key_exists('value', $filter)) { throw new \InvalidArgumentException('Фильтр не разрешён'); }
            $parts[] = self::identifier($name) . ' ' . $op . ' ' . $this->literal($filter['value'], $s['fields'][$name]);
            $seen[$name] = true;
        }
        foreach ($s['required_filters'] ?? [] as $field) {
            if (!isset($seen[$field])) { throw new \InvalidArgumentException('Не задан обязательный фильтр: ' . $field); }
        }
        $q = ['$format'=>'json', '$select'=>implode(',', array_unique($fields)), '$top'=>$limit + 1];
        // An explicit stable order is required for paging and repeatable totals.
        $order = [];
        foreach ($s['order_by'] ?? [] as $f) { $order[] = self::identifier($f) . ' asc'; }
        if ($order !== []) { $q['$orderby'] = implode(',', $order); }
        if ($skip !== 0) {
            if ($order === []) { throw new \InvalidArgumentException('Постраничный запрос не настроен'); }
            $q['$skip'] = $skip;
        }
        if ($parts !== []) { $q['$filter'] = implode(' and ', $parts); }
        $url = $this->base . '/' . rawurlencode(self::identifier($s['entity'])) . '?' . http_build_query($q, '', '&', PHP_QUERY_RFC3986);
        $result = $this->fetchRows($url,$fields,$limit);
        $this->verifyScopedRows($result['rows']);
        if ($documentDateField!==null && in_array($documentDateField,$fields,true)) {
            foreach ($result['rows'] as $row) {
                $stamp=substr((string)$row[$documentDateField],0,19);
                if ($stamp<$range['ge'] || $stamp>$range['le']) { throw new UpstreamError('scope_mismatch','1С'); }
            }
        }
        $result['has_more'] = $result['partial'];
        $result['partial'] = $result['partial'] || $skip !== 0;
        $this->journal?->event('odata_result','ok',$started,null,['alias'=>$alias,'rows'=>$result['row_count'],
            'partial'=>$result['partial'],'filter_fields'=>array_column($filters,'field')]);
        return ['source'=>$alias,'filters'=>$filters,'skip'=>$skip]+$result;
    }

    public function linkedOrderClosures(string $closureAlias,array $order): array
    {
        $columns=[
            'customer_order_closure'=>'ЗаказПокупателя_Key',
            'supplier_order_closure'=>'ЗаказПоставщику_Key',
        ];
        $field=$columns[$closureAlias] ?? null;
        $orderKey=$order['Ref_Key'] ?? null;
        $companyKey=$order['Организация_Key'] ?? null;
        $empty='00000000-0000-0000-0000-000000000000';
        if ($field===null || !Report::isGuid($orderKey) || !Report::isGuid($companyKey)
            || $orderKey===$empty || $companyKey===$empty) {
            throw new \InvalidArgumentException('Заказ и его организация должны быть однозначно подтверждены.');
        }
        $this->verifyReportScope([['field'=>'Организация_Key','op'=>'eq','value'=>$companyKey]]);
        $source=$this->source($closureAlias);
        $table=['entity'=>$source['entity'].'_Заказы'];
        $links=$this->lookupRows($table,['Ref_Key','LineNumber',$field],
            self::identifier($field).' eq '.$this->literal($orderKey,'guid'),min(24,$this->cap));
        if ($links['partial']) {
            throw new \InvalidArgumentException('Документы закрытия не выданы: 1С вернула неполную выборку связей.');
        }
        $headers=[];
        $seen=[];
        foreach ($links['rows'] as $line) {
            if ($line[$field]!==$orderKey || !Report::isGuid($line['Ref_Key']) || $line['Ref_Key']===$empty
                || !is_scalar($line['LineNumber']) || !ctype_digit((string)$line['LineNumber'])) {
                throw new UpstreamError('scope_mismatch','1С');
            }
            $identity=$line['Ref_Key'].':'.$line['LineNumber'];
            if (isset($seen[$identity])) { throw new UpstreamError('response','1С'); }
            $seen[$identity]=true;
            $headers[$line['Ref_Key']]=true;
        }
        $closed=[];
        foreach (array_chunk(array_keys($headers),8) as $keys) {
            $refConditions=array_map(fn(string $key): string=>'Ref_Key eq '.$this->literal($key,'guid'),$keys);
            $scope='Организация_Key eq '.$this->literal($companyKey,'guid').' and ('.implode(' or ',$refConditions).')';
            $result=$this->lookupRows($source,['Ref_Key','Number','Date','Организация_Key','Posted','DeletionMark'],$scope,count($keys));
            if ($result['partial'] || $result['row_count']!==count($keys)) {
                throw new \InvalidArgumentException('Документы закрытия не выданы: не подтверждены все связанные заголовки.');
            }
            $pending=array_fill_keys($keys,true);
            foreach ($result['rows'] as $header) {
                if ($header['Организация_Key']!==$companyKey || !isset($pending[$header['Ref_Key']])
                    || !is_bool($header['Posted']) || !is_bool($header['DeletionMark'])
                    || !is_string($header['Number']) || $header['Number']==='' || !is_string($header['Date'])
                    || !preg_match('/^\d{4}-\d{2}-\d{2}T/',$header['Date'])) {
                    throw new UpstreamError('scope_mismatch','1С');
                }
                unset($pending[$header['Ref_Key']]);
                if ($header['Posted'] && !$header['DeletionMark']) { $closed[]=$header; }
            }
        }
        usort($closed,static fn(array $a,array $b): int=>[$a['Date'],$a['Number'],$a['Ref_Key']]<=>[$b['Date'],$b['Number'],$b['Ref_Key']]);
        return $closed;
    }

    /**
     * The accounting publication returns subaccount and subledger rows even for an
     * account-level report. Never release a total from an unchecked page sequence.
     */
    public function readAccountingLedger(string $organization,string $start,string $end,array $accounts,bool $expanded=false,array $subledger=[]): array
    {
        $scope=[['field'=>'Организация_Key','op'=>'eq','value'=>$organization]];
        $this->verifyReportScope($scope);
        if ($organization==='00000000-0000-0000-0000-000000000000' || $start>$end
            || ($subledger!==[] && $accounts===[]) || count($accounts)>10
            || count(array_unique($accounts,SORT_REGULAR))!==count($accounts)) {
            throw new \InvalidArgumentException('Для ОСВ нужны одна организация, корректный период и допустимый набор счетов.');
        }
        $pageSize=$accounts===[]?512:64;
        $rowLimit=$accounts===[]?16384:1024;
        $timeLimit=$accounts===[]?45000000000:15000000000;
        $query=[
            'StartPeriod'=>$this->literal($start.'T00:00:00','date'),
            'EndPeriod'=>$this->literal($end.'T23:59:59','date'),
            'Condition'=>$this->accountingCondition($organization,$subledger),
            'Dimensions'=>$this->literal('Организация','string'),
            '$format'=>'json','$select'=>'*','$top'=>$pageSize+1,
        ];
        $fields=['Организация_Key','Account_Key',...AccountingLedger::AMOUNTS,
            ...($expanded?array_values(AccountingLedger::EXPANDED_AMOUNTS):[])];
        $fields=array_values(array_unique($fields));
        $optional=['Валюта_Key','ExtDimension1','ExtDimension1_Type','ExtDimension2','ExtDimension2_Type',
            'ExtDimension3','ExtDimension3_Type'];
        $started=hrtime(true);
        $rows=[];
        // Two account predicates leave room for both typed filters and the page arguments on IIS.
        $batches=$subledger===[] ? [$accounts] : array_chunk($accounts,2);
        foreach ($batches as $batch) {
            $scopedQuery=$query;
            if ($batch!==[]) {
                $conditions=[];
                foreach ($batch as $account) {
                    if ($account==='00000000-0000-0000-0000-000000000000') {
                        throw new \InvalidArgumentException('Укажите подтверждённый код бухгалтерского счёта.');
                    }
                    $conditions[]='Account_Key eq '.$this->literal($account,'guid');
                }
                $scopedQuery['AccountCondition']=$this->literal(implode(' or ',$conditions),'string');
            }
            $check=static function(array $row) use ($organization,$batch,$optional,$subledger): array {
                if (!Report::isGuid($row['Account_Key']) || strcasecmp((string)$row['Организация_Key'],$organization)!==0
                    || ($batch!==[] && !in_array(strtolower($row['Account_Key']),$batch,true))
                    || !AccountingLedger::matchesSubledger($row,$subledger,'')) {
                    throw new UpstreamError('scope_mismatch','1С');
                }
                return [$row['Account_Key'],...array_values(array_intersect_key($row,array_flip($optional)))];
            };
            $part=$this->accountingPages('BalanceAndTurnovers',$scopedQuery,$fields,$optional,$pageSize,$rowLimit-count($rows),
                $timeLimit-(hrtime(true)-$started),$check);
            array_push($rows,...$part);
        }
        $this->journal?->event('odata_result','ok',$started,null,['alias'=>'accounting_ledger',
            'rows'=>count($rows),'partial'=>false,'filter_fields'=>['Организация_Key',...($accounts===[]?[]:['Account_Key']),
                ...($subledger===[]?[]:['ExtDimension1','ExtDimension2','ExtDimension3'])]]);
        return $rows;
    }

    private function accountingCondition(string $organization,array $subledger,string $side=''): string
    {
        return $this->literal('Организация_Key eq '.$this->literal($organization,'guid')
            .$this->accountingSubledgerTerms($subledger,$side),'string',1536);
    }

    private function accountingSubledgerTerms(array $subledger,string $side=''): string
    {
        $condition='';
        foreach ($subledger as $type=>$guid) {
            if (!preg_match('/^StandardODATA\.(Catalog_[\pL\pN_]+)$/uD',(string)$type,$match)) {
                throw new \InvalidArgumentException('Тип бухгалтерского субконто не поддерживается.');
            }
            $reference=' eq cast('.$this->literal($guid,'guid').','.$this->literal($match[1],'string').')';
            $field='ExtDimension'.$side;
            $condition.=' and ('.$field.'1'.$reference.' or '.$field.'2'.$reference.' or '.$field.'3'.$reference.')';
        }
        return $condition;
    }

    public function readAccountingActivity(string $organization,string $account,array $period,bool $postings,array $subledger=[]): array
    {
        $this->verifyReportScope([['field'=>'Организация_Key','op'=>'eq','value'=>$organization]]);
        if ($organization==='00000000-0000-0000-0000-000000000000'
            || $account==='00000000-0000-0000-0000-000000000000' || $period[0]>$period[1]) {
            throw new \InvalidArgumentException('Укажите одну организацию, счёт и корректный период бухгалтерского отчёта.');
        }
        $company='Организация_Key eq '.$this->literal($organization,'guid');
        $key=$this->literal($account,'guid');
        $query=['StartPeriod'=>$this->literal($period[0].'T00:00:00','date'),
            'EndPeriod'=>$this->literal($period[1].'T23:59:59','date'),'$format'=>'json','$top'=>65];
        if ($postings) {
            $fields=['Recorder','Recorder_Type','Period','LineNumber','Active','Организация_Key','AccountDr_Key','AccountCr_Key','Сумма'];
            $optional=[];
            foreach (['Dr','Cr'] as $side) {
                for ($i=1;$i<=3;$i++) { $optional[]='ExtDimension'.$side.$i; $optional[]='ExtDimension'.$side.$i.'_Type'; }
            }
            $query+=['Condition'=>$this->literal($company.' and (AccountDr_Key eq '.$key.' or AccountCr_Key eq '.$key
                .') and Active eq true','string'),'Top'=>1025,'Order'=>$this->literal('Period,Recorder,LineNumber','string'),
                '$select'=>implode(',',array_merge($fields,$optional))];
            $function='RecordsWithExtDimensions';
        } else {
            $fields=['Организация_Key','Account_Key','BalancedAccount_Key','СуммаTurnoverDr','СуммаTurnoverCr'];
            $optional=['Валюта_Key','ВалютаBalanced_Key'];
            foreach (['ExtDimension','BalancedExtDimension'] as $prefix) {
                for ($i=1;$i<=3;$i++) { $optional[]=$prefix.$i; $optional[]=$prefix.$i.'_Type'; }
            }
            $query+=['Condition'=>$this->accountingCondition($organization,$subledger),
                'AccountCondition'=>$this->literal('Account_Key eq '.$key,'string'),
                'Dimensions'=>$this->literal('Организация','string')];
            $function='Turnovers';
        }
        $check=static function(array $row) use ($organization,$account,$period,$postings,$optional,$subledger): array {
            if (strcasecmp((string)$row['Организация_Key'],$organization)!==0) { throw new UpstreamError('scope_mismatch','1С'); }
            if ($postings) {
                $day=substr((string)$row['Period'],0,10);
                $date=\DateTimeImmutable::createFromFormat('!Y-m-d',$day);
                if ($row['Active']!==true || $day<$period[0] || $day>$period[1]
                    || $date===false || $date->format('Y-m-d')!==$day
                    || !Report::isGuid($row['AccountDr_Key']) || !Report::isGuid($row['AccountCr_Key'])
                    || !in_array(strtolower($account),[strtolower((string)$row['AccountDr_Key']),strtolower((string)$row['AccountCr_Key'])],true)) {
                    throw new UpstreamError('scope_mismatch','1С');
                }
                return [$row['Recorder_Type'],$row['Recorder'],$row['LineNumber']];
            }
            if (strcasecmp((string)$row['Account_Key'],$account)!==0 || !Report::isGuid($row['BalancedAccount_Key'])
                || !AccountingLedger::matchesSubledger($row,$subledger,'')) {
                throw new UpstreamError('scope_mismatch','1С');
            }
            return [$row['Account_Key'],$row['BalancedAccount_Key'],...array_values(array_intersect_key($row,array_flip($optional)))];
        };
        if ($postings && $subledger!==[]) {
            return $this->readNamedPostings($account,$company,$subledger,$query,$fields,$optional,$check);
        }
        return $this->accountingPages($function,$query,$fields,$optional,64,1024,15000000000,$check);
    }

    private function readNamedPostings(string $account,string $company,array $subledger,array $query,
        array $fields,array $optional,callable $check): array
    {
        $started=hrtime(true);
        $matches=static fn(array $row,string $side):bool=>strcasecmp((string)$row['Account'.$side.'_Key'],$account)===0
            && AccountingLedger::matchesSubledger($row,$subledger,$side);
        $rows=[];
        $seen=[];
        foreach (['Dr','Cr'] as $side) {
            $condition=$company.' and Active eq true and Account'.$side.'_Key eq '.$this->literal($account,'guid')
                .$this->accountingSubledgerTerms($subledger,$side);
            $scoped=array_replace($query,['Condition'=>$this->literal($condition,'string',1536),'$select'=>'*']);
            $checkSide=static function(array $row) use ($side,$matches,$check):array {
                $identity=$check($row);
                if (!$matches($row,$side)) { throw new UpstreamError('scope_mismatch','1С'); }
                return $identity;
            };
            $part=$this->accountingPages('RecordsWithExtDimensions',$scoped,$fields,$optional,64,1024,
                15000000000-(hrtime(true)-$started),$checkSide);
            foreach ($part as $row) {
                $id=json_encode([$row['Recorder_Type'],$row['Recorder'],$row['LineNumber']],JSON_THROW_ON_ERROR);
                if (isset($rows[$id]) && $rows[$id]!==$row) {
                    throw new \InvalidArgumentException('Проводка изменилась во время чтения карточки счёта.');
                }
                $rows[$id]=$row;
                $seen[$id][$side]=true;
                if (count($rows)>1024) { $this->journal?->event('accounting_pages','row_limit',$started);
                throw new \InvalidArgumentException('Бухгалтерская выборка превышает лимит строк.'); }
            }
        }
        foreach ($rows as $id=>$row) {
            foreach (['Dr','Cr'] as $side) {
                if ($matches($row,$side)!==isset($seen[$id][$side])) {
                    throw new \InvalidArgumentException('Не удалось подтвердить полноту проводок по обеим сторонам счёта.');
                }
            }
        }
        return array_values($rows);
    }

    public function readAccountingMatrix(string $organization,array $period,array $debit,array $credit,array $either,array $subledger=[]): array
    {
        $this->verifyReportScope([['field'=>'Организация_Key','op'=>'eq','value'=>$organization]]);
        $zero='00000000-0000-0000-0000-000000000000';
        if ($organization===$zero || $period[0]>$period[1] || ($either!==[] && ($debit!==[] || $credit!==[]))
            || count($debit)+count($credit)+count($either)>16 || in_array($zero,[...$debit,...$credit,...$either],true)
            || ($subledger!==[] && (($debit===[])===($credit===[])))) {
            throw new \InvalidArgumentException('Уточните организацию, период или отбор по счетам.');
        }
        $side=$subledger===[]?'':($debit!==[]?'Dr':'Cr');
        $term=fn(string $field,array $keys):string=>'('.implode(' or ',array_map(fn(string $key):string=>
            $field.' eq '.$this->literal($key,'guid'),$keys)).')';
        $query=['StartPeriod'=>$this->literal($period[0].'T00:00:00','date'),
            'EndPeriod'=>$this->literal($period[1].'T23:59:59','date'),
            'Condition'=>$this->accountingCondition($organization,$subledger,$side),
            'Dimensions'=>$this->literal('Организация','string'),'$format'=>'json','$top'=>65];
        $fields=['Организация_Key','AccountDr_Key','AccountCr_Key','СуммаTurnover'];
        $optional=['ВалютаDr_Key','ВалютаCr_Key'];
        foreach (['Dr','Cr'] as $axis) {
            for ($i=1;$i<=3;$i++) { $optional[]='ExtDimension'.$axis.$i; $optional[]='ExtDimension'.$axis.$i.'_Type'; }
        }
        $started=hrtime(true);
        $batches=match ($side) {
            'Dr'=>array_map(static fn(array $batch):array=>[$batch,[]],array_chunk(array_values(array_unique($debit)),2)),
            'Cr'=>array_map(static fn(array $batch):array=>[[],$batch],array_chunk(array_values(array_unique($credit)),2)),
            default=>[[$debit,$credit]],
        };
        $rows=[];
        foreach ($batches as [$batchDebit,$batchCredit]) {
            $scopedQuery=$query;
            $filters=[];
            if ($batchDebit!==[]) { $filters[]=$term('AccountDr_Key',$batchDebit); }
            if ($batchCredit!==[]) { $filters[]=$term('AccountCr_Key',$batchCredit); }
            if ($either!==[]) { $filters[]='('.$term('AccountDr_Key',$either).' or '.$term('AccountCr_Key',$either).')'; }
            if ($filters!==[]) { $scopedQuery['$filter']=implode(' and ',$filters); }
            $check=static function(array $row) use ($organization,$batchDebit,$batchCredit,$either,$optional,$subledger,$side):array {
                $dr=$row['AccountDr_Key'];
                $cr=$row['AccountCr_Key'];
                if ($row['Организация_Key']!==$organization || !Report::isGuid($dr) || !Report::isGuid($cr)
                    || ($batchDebit!==[] && !in_array($dr,$batchDebit,true)) || ($batchCredit!==[] && !in_array($cr,$batchCredit,true))
                    || ($either!==[] && !in_array($dr,$either,true) && !in_array($cr,$either,true))
                    || !AccountingLedger::matchesSubledger($row,$subledger,$side)) {
                    throw new UpstreamError('scope_mismatch','1С');
                }
                return [$dr,$cr,...array_values(array_intersect_key($row,array_flip($optional)))];
            };
            $batchRows=$this->accountingPages('DrCrTurnovers',$scopedQuery,$fields,$optional,64,1024-count($rows),
                15000000000-(hrtime(true)-$started),$check);
            array_push($rows,...$batchRows);
        }
        $this->journal?->event('odata_result','ok',$started,null,['alias'=>'accounting_matrix','rows'=>count($rows),
            'partial'=>false,'filter_fields'=>['Организация_Key',...($debit!==[] || $either!==[]?['AccountDr_Key']:[]),
                ...($credit!==[] || $either!==[]?['AccountCr_Key']:[]),
                ...($subledger===[]?[]:['ExtDimension'.$side.'1','ExtDimension'.$side.'2','ExtDimension'.$side.'3'])]]);
        return $rows;
    }

    public function accountingRecorders(string $organization,array $postings,callable $guard): array
    {
        $allowed=[
            'ПлатежноеПоручениеВходящее'=>'Входящее платёжное поручение',
            'ПлатежноеПоручениеИсходящее'=>'Исходящее платёжное поручение',
            'ПлатежныйОрдерПоступлениеДенежныхСредств'=>'Платёжный ордер поступления средств',
            'ПлатежныйОрдерСписаниеДенежныхСредств'=>'Платёжный ордер списания средств',
            'ПлатежноеТребованиеПолученное'=>'Полученное платёжное требование',
            'ПоступлениеТоваровУслуг'=>'Поступление товаров и услуг',
        ];
        $records=[];
        $prefix='StandardODATA.Document_';
        $this->verifyReportScope([['field'=>'Организация_Key','op'=>'eq','value'=>$organization]]);
        foreach ($postings as $row) {
            $type=is_string($row['Recorder_Type']) && str_starts_with($row['Recorder_Type'],$prefix)
                ?substr($row['Recorder_Type'],strlen($prefix)):'';
            if (!isset($allowed[$type]) || !Report::isGuid($row['Recorder'])) {
                throw new \InvalidArgumentException('Тип документа карточки пока не подтверждён для чтения.');
            }
            $records[$type][$row['Recorder']]=true;
        }
        if (array_sum(array_map('count',$records))>160) {
            throw new \InvalidArgumentException('В выбранном периоде больше 160 документов карточки. Уменьшите период.');
        }
        $verified=[];
        $scope='Организация_Key eq '.$this->literal($organization,'guid');
        foreach ($records as $type=>$keys) {
            foreach (array_chunk(array_keys($keys),10) as $batch) {
                $guard();
                $conditions=array_map(fn(string $key):string=>'Ref_Key eq '.$this->literal($key,'guid'),$batch);
                $response=$this->fetchLookup(['entity'=>'Document_'.$type],['Ref_Key','Организация_Key','Date','Number'],
                    $scope.' and ('.implode(' or ',$conditions).')',count($batch));
                if ($response['partial'] || $response['row_count']!==count($batch)) {
                    throw new \InvalidArgumentException('1С не вернула полный набор документов карточки по указанной организации.');
                }
                foreach ($response['rows'] as $row) {
                    $ref=$row['Ref_Key'];
                    $stamp=substr((string)$row['Date'],0,19);
                    $date=\DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s',$stamp);
                    if ($row['Организация_Key']!==$organization || !in_array($ref,$batch,true) || isset($verified[$prefix.$type][$ref])
                        || $date===false || $date->format('Y-m-d\TH:i:s')!==$stamp || !is_string($row['Number']) || $row['Number']==='') {
                        throw new UpstreamError('scope_mismatch','1С');
                    }
                    $verified[$prefix.$type][$ref]=$row+['label'=>$allowed[$type]];
                }
            }
        }
        return $verified;
    }

    private function accountingPages(string $function,array $query,array $fields,array $optional,
        int $pageSize,int $rowLimit,int $timeLimit,callable $check): array
    {
        $base=$this->base.'/'.rawurlencode('AccountingRegister_Хозрасчетный').'/'.$function.'?';
        $seen=[];
        $rows=[];
        $overlap=null;
        $started=hrtime(true);
        for ($offset=0;$offset<=$rowLimit;$offset+=$pageSize) {
            if (hrtime(true)-$started>$timeLimit) {
                $this->journal?->event('accounting_pages','timeout',$started);
                throw new \InvalidArgumentException('Превышено время чтения полной бухгалтерской выборки.');
            }
            $url=$base.http_build_query($query+['$skip'=>$offset],'','&',PHP_QUERY_RFC3986);
            $page=$this->fetchRows($url,$fields,$pageSize+1,$optional);
            if ($page['partial'] || ($overlap!==null && ($page['rows'][0] ?? null)!==$overlap)) {
                $this->journal?->event('accounting_pages','overlap_or_incomplete',$started);
                throw new \InvalidArgumentException('Состав страниц бухгалтерской выборки изменился.');
            }
            $overlap=$page['rows'][$pageSize] ?? null;
            foreach (array_slice($page['rows'],0,$pageSize) as $row) {
                $key=json_encode($check($row),JSON_THROW_ON_ERROR);
                if (isset($seen[$key])) {
                    $this->journal?->event('accounting_pages','duplicate_row',$started);
                throw new \InvalidArgumentException('Обнаружен повтор строки бухгалтерской выборки.');
                }
                $seen[$key]=true;
                $rows[]=$row;
            }
            if ($overlap===null && count($rows)<=$rowLimit) {
                return $rows;
            }
        }
        throw new \InvalidArgumentException('Бухгалтерская выборка превышает лимит строк.');
    }

    public function accountingChart(bool $activeOnly=false): array
    {
        $fields=['Ref_Key','Code','Description','Parent_Key','OffBalance','Type'];
        if ($activeOnly) { $fields[]='DeletionMark'; }
        $path=$this->base.'/'.rawurlencode('ChartOfAccounts_Хозрасчетный').'?';
        $chart=[];
        for ($offset=0;$offset<640;$offset+=80) {
            $query=['$format'=>'json','$select'=>implode(',',$fields),'$orderby'=>'Code,Ref_Key','$top'=>81,'$skip'=>$offset];
            if ($activeOnly) { $query['$filter']='DeletionMark eq false'; }
            $page=$this->fetchRows($path.http_build_query($query,'','&',PHP_QUERY_RFC3986),$fields,80);
            foreach ($page['rows'] as $row) {
                if (!Report::isGuid($row['Ref_Key']) || !Report::isGuid($row['Parent_Key'])
                    || isset($chart[$row['Ref_Key']]) || !is_string($row['Code']) || trim($row['Code'])===''
                    || !is_string($row['Description']) || !is_bool($row['OffBalance'])
                    || ($activeOnly && $row['DeletionMark']!==false)) {
                    throw new UpstreamError('response','1С');
                }
                $chart[$row['Ref_Key']]=$row;
            }
            if (!$page['partial']) { return $chart; }
            if ($page['row_count']!==80) {
                throw new \InvalidArgumentException('ОСВ не рассчитана. Публикация 1С вернула непроверенную страницу плана счетов.');
            }
        }
        throw new \InvalidArgumentException('ОСВ не рассчитана. План счетов превышает предел чтения.');
    }

    public function accountingSubconto(string $account): array
    {
        $fields=['Ref_Key','DeletionMark','ExtDimensionTypes'];
        $query=['$format'=>'json','$select'=>implode(',',$fields),'$top'=>2,
            '$filter'=>'Ref_Key eq '.$this->literal($account,'guid').' and DeletionMark eq false'];
        $page=$this->fetchRows($this->base.'/'.rawurlencode('ChartOfAccounts_Хозрасчетный').'?'
            .http_build_query($query,'','&',PHP_QUERY_RFC3986),$fields,1,[],['ExtDimensionTypes']);
        if ($page['partial'] || $page['row_count']!==1 || strcasecmp((string)$page['rows'][0]['Ref_Key'],$account)!==0
            || $page['rows'][0]['DeletionMark']!==false) {
            throw new UpstreamError('scope_mismatch','1С');
        }
        $dimensions=[];
        $keys=[];
        foreach ($page['rows'][0]['ExtDimensionTypes'] as $entry) {
            $line=is_array($entry)?($entry['LineNumber']??null):null;
            $key=is_array($entry)?($entry['ExtDimensionType_Key']??null):null;
            if ((!is_string($line) && !is_int($line)) || !preg_match('/^[1-3]$/D',(string)$line)
                || !Report::isGuid($key) || !is_bool($entry['TurnoversOnly']??null) || isset($dimensions[$line])) {
                throw new UpstreamError('response','1С');
            }
            $keys[strtolower($key)]=true;
            $dimensions[$line]=$entry;
        }
        if ($dimensions===[]) { return []; }
        $filters=array_map(fn(string $key):string=>'Ref_Key eq '.$this->literal($key,'guid'),array_keys($keys));
        $fields=['Ref_Key','Description','DeletionMark'];
        $query=['$format'=>'json','$select'=>implode(',',$fields),'$top'=>count($keys)+1,'$filter'=>implode(' or ',$filters)];
        $data=$this->fetchRows($this->base.'/'.rawurlencode('ChartOfCharacteristicTypes_ВидыСубконтоХозрасчетные').'?'
            .http_build_query($query,'','&',PHP_QUERY_RFC3986),$fields,count($keys));
        if ($data['partial']) { throw new UpstreamError('response','1С'); }
        $labels=[];
        foreach ($data['rows'] as $row) {
            $key=strtolower((string)$row['Ref_Key']);
            if (!isset($keys[$key]) || isset($labels[$key]) || $row['DeletionMark']!==false
                || !is_string($row['Description']) || trim($row['Description'])==='') {
                throw new UpstreamError('response','1С');
            }
            $labels[$key]=Report::publicText($row['Description']);
        }
        if (count($labels)!==count($keys)) { throw new UpstreamError('response','1С'); }
        ksort($dimensions);
        return array_map(static fn(array $entry):array=>['name'=>$labels[strtolower($entry['ExtDimensionType_Key'])],
            'turnovers_only'=>$entry['TurnoversOnly']],array_values($dimensions));
    }

    public function resolveAccountingOrganization(string $name): array
    {
        $result=$this->resolveName('organizations',$name);
        if (!in_array($result['status'],['not_found','refine'],true)) { return $result; }
        $source=$this->source('organizations');
        $fields=['Ref_Key','Description','НаименованиеПолное'];
        $key=self::normalizedName($name,true);
        if ($key==='') { return $result; }
        $candidates=[];
        $seen=[];
        $pageSize=min(32,$this->cap);
        // The published full name is readable, but using it in a server-side filter returns HTTP 500.
        for ($offset=0;$offset<2*$pageSize;$offset+=$pageSize) {
            $page=$this->lookupRows($source,$fields,'DeletionMark eq false',$pageSize,$offset);
            foreach ($page['rows'] as $row) {
                $ref=strtolower((string)$row['Ref_Key']);
                if (!Report::isGuid($ref) || $ref==='00000000-0000-0000-0000-000000000000'
                    || isset($seen[$ref]) || !is_string($row['Description']) || $row['Description']==='') {
                    return ['status'=>'refine','candidates'=>[]];
                }
                $seen[$ref]=true;
                if ($key===self::normalizedName($row['Description'],true)
                    || $key===self::normalizedName((string)$row['НаименованиеПолное'],true)) {
                    $candidates[]=['ref_key'=>$ref,'name'=>$row['Description']];
                }
            }
            if (!$page['partial']) {
                return count($candidates)===1?['status'=>'resolved','match'=>$candidates[0]]:
                    ['status'=>$candidates===[]?'not_found':'ambiguous','candidates'=>$candidates];
            }
            if ($page['row_count']!==$pageSize) { break; }
        }
        return ['status'=>'refine','candidates'=>$candidates];
    }

    public function resolveAccountingContract(string $name,string $organization,?string $counterparty): array
    {
        $source=$this->source('contracts');
        $condition='Организация_Key eq '.$this->literal($organization,'guid').' and DeletionMark eq false'
            .' and Description eq '.$this->literal($name,'string');
        if ($counterparty!==null) { $condition.=' and Owner_Key eq '.$this->literal($counterparty,'guid'); }
        $result=$this->lookupRows($source,['Ref_Key','Description','Организация_Key','Owner_Key','DeletionMark'],$condition,2);
        foreach ($result['rows'] as $row) {
            if ($row['Организация_Key']!==$organization || ($counterparty!==null && $row['Owner_Key']!==$counterparty)
                || $row['DeletionMark']!==false || !Report::isGuid($row['Ref_Key']) || !is_string($row['Description'])
                || mb_strtolower($row['Description'])!==mb_strtolower($name)) {
                throw new UpstreamError('scope_mismatch','1С');
            }
        }
        if ($result['partial'] || $result['row_count']>1) { return ['status'=>'ambiguous']; }
        if ($result['rows']===[]) { return ['status'=>'not_found']; }
        return ['status'=>'resolved','match'=>['name'=>$result['rows'][0]['Description'],'ref_key'=>$result['rows'][0]['Ref_Key']]];
    }

    public function accountingAnalyticLabels(string $type,array $refs): array
    {
        $allowed=[
            'StandardODATA.Catalog_СтатьиДвиженияДенежныхСредств'=>'cash_articles',
            'StandardODATA.Catalog_Контрагенты'=>'counterparties',
            'StandardODATA.Catalog_ДоговорыКонтрагентов'=>'contracts',
        ];
        $bank=$type==='StandardODATA.Catalog_БанковскиеСчета';
        $source=isset($allowed[$type])?$this->referenceSource($allowed[$type])
            :($bank?['entity'=>'Catalog_БанковскиеСчета']:null);
        if ($source===null) { throw new \InvalidArgumentException('Тип субконто ещё не подключён к бухгалтерскому отчёту.'); }
        $labels=[];
        foreach (array_chunk($refs,16) as $batch) {
            if ($this->accountingLookupRequests>=96) {
                throw new \InvalidArgumentException('Детализация не сформирована. Превышен лимит расшифровки субконто.');
            }
            $this->accountingLookupRequests++;
            $clauses=array_map(fn(string $key): string=>'Ref_Key eq '.$this->literal($key,'guid'),$batch);
            $result=$this->fetchLookup($source,['Ref_Key','Description'],implode(' or ',$clauses),count($clauses));
            if ($result['partial']) { throw new UpstreamError('response','1С'); }
            foreach ($result['rows'] as $row) {
                if (!isset($row['Ref_Key'],$row['Description']) || !in_array($row['Ref_Key'],$batch,true)
                    || !is_string($row['Description'])) { throw new UpstreamError('response','1С'); }
                $label=$row['Description'];
                $labels[$row['Ref_Key']]=$bank?(preg_replace_callback('/(?<!\d)\d(?:[\s-]*\d){11,}(?!\d)/u',
                    static fn(array $match): string=>'•••• '.substr(preg_replace('/\D/','',$match[0]) ?? '',-4),$label) ?? ''):$label;
            }
        }
        return $labels;
    }

    private function fetchRows(string $url, array $fields, int $limit, array $optional=[],array $collections=[]): array
    {
        $auth = [(string)($this->cfg['username'] ?? ''), (string)($this->cfg['password'] ?? '')];
        if ($auth[0] === '' || $auth[1] === '') { throw new \RuntimeException('OData credentials not configured'); }
        $obj = $this->http->json('GET', $url, ['Accept: application/json'], null, $auth);
        $rows = $obj['value'] ?? $obj['d']['results'] ?? null;
        if (!is_array($rows) || !array_is_list($rows)) { throw new UpstreamError('response','1С'); }
        $partial = count($rows) > $limit || !empty($obj['@odata.nextLink']) || !empty($obj['odata.nextLink']) || !empty($obj['d']['__next']) || !empty($obj['__next']);
        $out = [];
        foreach (array_slice($rows, 0, $limit) as $row) {
            if (!is_array($row)) { throw new UpstreamError('response','1С'); }
            $clean = [];
            foreach ($fields as $f) {
                if (!array_key_exists($f, $row)
                    || (in_array($f,$collections,true) ? !is_array($row[$f]) || !array_is_list($row[$f])
                        : !(is_scalar($row[$f]) || $row[$f] === null))) {
                    throw new UpstreamError('response','1С');
                }
                $clean[$f] = $row[$f];
            }
            foreach ($optional as $f) {
                $value=$row[$f] ?? null;
                if ($value!==null && !is_scalar($value)) { throw new UpstreamError('response','1С'); }
                $clean[$f]=$value;
            }
            $out[] = $clean;
        }
        return ['rows'=>$out,'row_count'=>count($out),'partial'=>$partial];
    }

    public function total(string $alias, string $field, array $filters): array
    {
        $s = $this->source($alias);
        if (!in_array($field, $s['sum_fields'] ?? [], true) || ($s['fields'][$field] ?? null) !== 'number') {
            throw new \InvalidArgumentException('Суммирование этого поля не разрешено');
        }
        $r = $this->read($alias, [$field], $filters, $this->cap);
        if ($r['partial']) {
            return ['source'=>$alias,'field'=>$field,'filters'=>$filters,'partial'=>true,'total'=>null,'reason'=>'Слишком много строк; требуется меньший период или серверный итоговый регистр'];
        }
        if ($r['rows'] === []) {
            return ['source'=>$alias,'field'=>$field,'filters'=>$filters,'partial'=>false,'total'=>null,
                'row_count'=>0,'reason'=>'1С не вернула строк'];
        }
        $sum = '0.000000';
        foreach ($r['rows'] as $row) {
            $v = $row[$field];
            if ((!is_string($v) && !is_int($v)) || !preg_match('/^-?\d{1,15}(?:\.\d{1,6})?$/D', (string)$v)) {
                throw new \RuntimeException('Числовой формат не позволяет корректно суммировать');
            }
            $sum = bcadd($sum, (string)$v, 6);
        }
        return ['source'=>$alias,'field'=>$field,'filters'=>$filters,'partial'=>false,'total'=>$sum,'row_count'=>$r['row_count']];
    }
}

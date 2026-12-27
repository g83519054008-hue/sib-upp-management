<?php
declare(strict_types=1);
namespace Sib\Management;

/** PHP port of src/odata/client.ts (read path), pagination.ts, register-rows.ts; MIT. */
final class McpReader
{
    private const TTL=3600;
    private const RECHECK=15;
    private ?array $meta=null;
    private int $loaded=0;
    private int $deadline;
    private string $base;
    private array $auth;
    private int $cap;
    private int $analyticsCap;
    private ?string $cacheFile=null;
    public function __construct(private Transport $http,array $cfg,?string $cacheDir=null)
    {
        $this->deadline=hrtime(true)+240_000_000_000;
        $this->base=Config::url((string)($cfg['base_url']??''),!($cfg['allow_internal_http']??false));
        $this->auth=[(string)($cfg['username']??''),(string)($cfg['password']??'')];
        $this->cap=min(10000,max(1,(int)($cfg['max_rows']??1000)));
        $this->analyticsCap=min(100000,max(1000,(int)($cfg['analytics_max_rows']??50000)));
        if ($cacheDir!==null && is_dir($cacheDir) && !is_link($cacheDir) && !(fileperms($cacheDir)&0027))
            $this->cacheFile=$cacheDir.'/mcp-schema-v1-'.hash('sha256',$this->base."\0".$this->auth[0]."\0".$this->auth[1]).'.json';
    }
    public function metadata(bool $force=false):array
    {
        if (!$force && $this->meta!==null) return $this->meta;
        $f=$this->cacheFile;
        if (!$force && $f && is_file($f) && !is_link($f) && !(fileperms($f)&0077) && time()-filemtime($f)<self::TTL && filesize($f)<30*1024*1024) {
            $v=json_decode((string)file_get_contents($f),true,64);
            if (is_array($v) && !empty($v['entities']) && isset($v['odataVersion'],$v['types'],$v['functions'])) {
                $this->loaded=(int)filemtime($f); return $this->meta=$v;
            }
        }
        if (hrtime(true)>=$this->deadline) throw new UpstreamError('timeout','1С');
        if (!$this->http instanceof MetadataTransport || in_array('',$this->auth,true)) throw new UpstreamError('configuration','1С');
        $this->meta=McpMetadata::parse($this->http->metadata($this->base.'/$metadata',$this->auth));
        $this->loaded=time();
        if ($f) {
            $tmp=$f.'.'.bin2hex(random_bytes(6));
            $h=@fopen($tmp,'xb');
            if ($h) {
                try { if (@chmod($tmp,0600)) { $json=json_encode($this->meta,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE); if (fwrite($h,$json)===strlen($json)) @rename($tmp,$f); } }
                finally { fclose($h); if (is_file($tmp)) @unlink($tmp); }
            }
        }
        return $this->meta;
    }
    public function entity(string $name):array
    {
        McpQuery::identifier($name);
        $m=$this->metadata();
        if (!isset($m['entities'][$name]) && time()-$this->loaded>=self::RECHECK) $m=$this->metadata(true);
        if (!isset($m['entities'][$name])) throw new \InvalidArgumentException('Объект не опубликован: '.$name);
        return $m['entities'][$name];
    }
    public function get(string $entity,array $opts=[],?string $ref=null,?string $fn=null,array $functionArgs=[]):array
    {
        $path=$this->base.'/'.rawurlencode(McpQuery::identifier($entity));
        if ($ref!==null) $path.='('.rawurlencode(McpQuery::guid($ref)).')';
        if ($fn!==null) $path.='/'.McpQuery::identifier($fn);
        if (in_array('',$this->auth,true)) throw new UpstreamError('configuration','1С');
        $url=$path.McpQuery::query($opts).($functionArgs!==[]?'&'.http_build_query($functionArgs,'','&',PHP_QUERY_RFC3986):'');
        $remaining=(int)(($this->deadline-hrtime(true))/1_000_000);
        if ($remaining<1) throw new UpstreamError('timeout','1С');
        for ($attempt=0;;$attempt++) {
            try {
                return $this->http instanceof TimedTransport?$this->http->jsonWithin($remaining,'GET',$url,['Accept: application/json'],null,$this->auth):
                    $this->http->json('GET',$url,['Accept: application/json'],null,$this->auth);
            } catch (UpstreamError $e) {
                if ($attempt>=1 || !in_array($e->reason,['timeout','connection','rate_limit'],true)) throw $e;
                usleep(250000);
                $remaining=(int)(($this->deadline-hrtime(true))/1_000_000);
                if ($remaining<1) throw $e;
            }
        }
    }
    /** The upstream fetchAll contract: never use $skip on registers. One capped query, or stable Ref_Key paging. */
    public function fetchAll(string $name,array $opts,int $maxRows,int $pageSize):array
    {
        $refTable=preg_match('/^(Catalog|Document|ChartOfAccounts|ChartOfCharacteristicTypes)_[^\/(]+$/D',$name)===1;
        if ($refTable) $opts['orderby']=McpQuery::stableOrderBy($opts['orderby']??null);
        $rows=[]; $partial=false;
        do {
            $top=$refTable?min($pageSize,$maxRows-count($rows)):$maxRows;
            if ($top<=0) break;
            $obj=$this->get($name,array_replace($opts,['top'=>$top,'skip'=>$refTable?count($rows):0]));
            $batch=$obj['value']??$obj['d']['results']??null;
            if (!is_array($batch)||!array_is_list($batch)) throw new UpstreamError('response','1С');
            foreach ($batch as $row) if (!is_array($row)) throw new UpstreamError('response','1С');
            array_push($rows,...array_slice($batch,0,$top));
            $partial=count($batch)>$top||!empty($obj['@odata.nextLink'])||!empty($obj['odata.nextLink'])||!empty($obj['d']['__next'])||!empty($obj['__next']);
            // 1C normally has no automatic pages. Never follow untrusted links or pretend they are complete.
            if ($partial || count($batch)<$top || !$refTable) break;
        } while (count($rows)<$maxRows);
        return ['rows'=>$rows,'truncated'=>$partial||count($rows)>=$maxRows];
    }
    /** Upstream aggregate.ts: full scan, explicit overflow, monthly document windows. */
    public function aggregateRows(string $set,array $opts):array
    {
        $r=$this->fetchAll($set,$opts,$this->analyticsCap+1,1000);
        if ($r['truncated'] || count($r['rows'])>$this->analyticsCap) throw new McpSelectionOverflow($set);
        // Keep only requested scalar fields; an OData response may include metadata or extra fields.
        if (isset($opts['select'])) {
            $allowed=array_flip($opts['select']);
            return array_map(static function(array $row) use ($allowed):array {
                $clean=array_intersect_key($row,$allowed);
                foreach ($clean as $v) if ($v!==null&&!is_scalar($v)) throw new UpstreamError('response','1С');
                return $clean;
            },$r['rows']);
        }
        return $r['rows'];
    }

    public function collectDocuments(string $set,array $select,array $conditions,string $from,string $to):array
    {
        if (!McpQuery::day($from)||!McpQuery::day($to)||$from>$to) throw new \InvalidArgumentException('Корректный период from/to: YYYY-MM-DD.');
        $e=$this->entity($set);
        foreach (array_unique([...$select,'Date']) as $field) McpQuery::field($e,$field);
        $filter=implode(' and ',[...$conditions,"Date ge datetime'{$from}T00:00:00'","Date le datetime'{$to}T23:59:59'"]);
        try {
            return ['rows'=>$this->aggregateRows($set,['select'=>$select,'filter'=>$filter,'orderby'=>'Date asc']),'windows'=>1];
        } catch (McpSelectionOverflow $ex) {
            if (substr($from,0,7)===substr($to,0,7)) throw $ex;
            $rows=[];$windows=0;$start=new \DateTimeImmutable($from);
            while ($start->format('Y-m-d')<=$to) {
                $end=min($to,$start->modify('last day of this month')->format('Y-m-d'));
                $part=$this->collectDocuments($set,$select,$conditions,$start->format('Y-m-d'),$end);
                array_push($rows,...$part['rows']);$windows+=$part['windows'];
                if (count($rows)>$this->analyticsCap) throw $ex;
                $start=(new \DateTimeImmutable($end))->modify('+1 day');
            }
            return ['rows'=>$rows,'windows'=>$windows];
        }
    }

    public function analyticsLimit():int { return $this->analyticsCap; }

    public function flatRegister(string $name):array
    {
        $base=str_ends_with($name,'_RecordType')?substr($name,0,-11):$name;
        McpQuery::identifier($base);
        if (!in_array(McpMetadata::classify($base)['class'],['accumulationRegister','accountingRegister','informationRegister','calculationRegister'],true))
            throw new \InvalidArgumentException('Это не регистр. Используйте read_schema_read_catalog или read_document_search_documents.');
        $m=$this->metadata(); $records=$base.'_RecordType';
        if (!empty($m['entities'][$records]['properties'])) return $m['entities'][$records];
        $own=$this->entity($base);
        if (!empty($this->meta['entities'][$records]['properties'])) return $this->meta['entities'][$records];
        if (isset($own['properties']['RecordSet'])) throw new \InvalidArgumentException('Регистр не имеет опубликованной таблицы записей _RecordType.');
        return $own;
    }
    public function readRows(array $e,array $a,array $extra=[]):array
    {
        $select=array_values(array_unique($a['select']));
        foreach ($select as $f) McpQuery::field($e,$f);
        $order=$a['orderBy']??null;
        if ($order!==null) { McpQuery::field($e,$order); if (!in_array($order,$select,true)) $select[]=$order; }
        $conditions=$extra;
        if (isset($a['query'])) {
            McpQuery::field($e,'Description');
            foreach (preg_split('/\s+/u',trim($a['query']),-1,PREG_SPLIT_NO_EMPTY)?:[] as $word) $conditions[]=McpQuery::contains('Description',$word);
        }
        foreach ($a['filters']??[] as $f) $conditions[]=McpQuery::condition($e,$f,$this->metadata()['entities']);
        $opts=['select'=>$select];
        if ($conditions!==[]) $opts['filter']=implode(' and ',$conditions);
        $sign=($a['descending']??false)?-1:1;
        if ($order!==null) $opts['orderby']=$order.($sign===-1?' desc':' asc');
        $r=$this->fetchAll($e['entitySet'],$opts,$this->cap+1,min(1000,$this->cap+1));
        $capped=$r['truncated']||count($r['rows'])>$this->cap;
        $rows=[];
        foreach (array_slice($r['rows'],0,$this->cap) as $row) {
            $clean=[];
            foreach ($select as $f) {
                if (!array_key_exists($f,$row) || ($row[$f]!==null&&!is_scalar($row[$f]))) throw new UpstreamError('response','1С');
                $clean[$f]=$row[$f];
            }
            $rows[]=$clean;
        }
        $integer=$order!==null&&in_array($e['properties'][$order]['type'],['Edm.Int64','Edm.Int32','Edm.Int16','Edm.Byte','Edm.SByte'],true);
        $decimal=$order!==null&&in_array($e['properties'][$order]['type'],['Edm.Decimal','Edm.Double','Edm.Single'],true);
        usort($rows,static function($a,$b)use($order,$sign,$integer,$decimal):int {
            if ($order!==null) {
                $x=$a[$order];$y=$b[$order];
                $cmp=$integer&&preg_match('/^-?\d+$/D',(string)$x)&&preg_match('/^-?\d+$/D',(string)$y)?bccomp((string)$x,(string)$y,0):
                    ($decimal&&is_numeric($x)&&is_numeric($y)?((float)$x<=>(float)$y):(is_int($x)&&is_int($y)?$x<=>$y:strcmp((string)$x,(string)$y)));
                if ($cmp) return $sign*$cmp;
            }
            return strcmp(json_encode(array_values($a),JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),json_encode(array_values($b),JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
        });
        return ['rows'=>$rows,'capped'=>$capped,'limit'=>$this->cap,'select'=>$select,'entity'=>$e];
    }
    public function readCatalog(array $a):array
    {
        $e=$this->entity($a['catalog']);
        if (!in_array($e['class'],['catalog','chartOfAccounts'],true)||!isset($e['properties']['Ref_Key'])||isset($e['properties']['LineNumber']))
            throw new \InvalidArgumentException('Это не плоский справочник.');
        $hidden=empty($a['includeDeleted'])&&isset($e['properties']['DeletionMark'])&&!in_array('DeletionMark',array_column($a['filters']??[],'field'),true);
        return $this->readRows($e,$a,$hidden?['DeletionMark eq false']:[])+['deletedHidden'=>$hidden];
    }
    public function readRegister(array $a):array
    {
        $e=$this->flatRegister($a['register']);$extra=[];
        if (isset($a['organization'])) {
            McpQuery::field($e,'Организация_Key');$extra[]='Организация_Key eq '.McpQuery::guid($a['organization']);
        }
        foreach (['from'=>'ge','to'=>'le'] as $name=>$op) if (isset($a[$name])) {
            McpQuery::field($e,'Period');
            $extra[]=McpQuery::condition($e,['field'=>'Period','op'=>$op,'value'=>$a[$name]],$this->metadata()['entities']);
        }
        return $this->readRows($e,$a,$extra);
    }

    /** Upstream orgs.ts: cached organization list and normalized, unambiguous name lookup. */
    private ?array $organizations=null;
    public function organizations():array
    {
        if ($this->organizations!==null) return $this->organizations;
        $r=$this->readCatalog(['catalog'=>'Catalog_Организации','select'=>['Ref_Key','Description']]);
        if ($r['capped']) throw new \InvalidArgumentException('Список организаций неполон; найдите организацию через фильтр справочника.');
        return $this->organizations=array_map(static fn($v)=>['ref'=>$v['Ref_Key'],'name'=>$v['Description']],$r['rows']);
    }
    public function resolveOrganization(string $query):string
    {
        $norm=static fn($v)=>trim(preg_replace('/\s+/u',' ',str_replace(['ё','"',"'",'«','»','“','”','„','‘','’','`'],['е','','','','','','','','','',''],mb_strtolower($v)))??'');
        $q=$norm($query);
        if ($q==='') throw new \InvalidArgumentException('Пустое название организации.');
        $found=array_values(array_filter($this->organizations(),static fn($o)=>str_contains($norm($o['name']),$q)));
        if ($found===[]) throw new \InvalidArgumentException('Организация не найдена. Список — read_system_list_organizations.');
        $exact=array_values(array_filter($found,static fn($o)=>$norm($o['name'])===$q));
        if (count($exact)===1) return $exact[0]['ref'];
        if (count($found)!==1) throw new \InvalidArgumentException('Подходит несколько организаций: '.implode(', ',array_column($found,'name')));
        return $found[0]['ref'];
    }

    /** Upstream document-names.ts: explicit compact mode, batch name resolution, non-fatal unavailable reference catalogs. */
    private array $names=[];
    public function compact(array $rows):array
    {
        $map=['Контрагент_Key'=>'Catalog_Контрагенты','Организация_Key'=>'Catalog_Организации','ДоговорКонтрагента_Key'=>'Catalog_ДоговорыКонтрагентов',
            'ВалютаВзаиморасчетов_Key'=>'Catalog_Валюты','ВалютаДокумента_Key'=>'Catalog_Валюты','Договор_Key'=>'Catalog_ДоговорыКонтрагентов','Партнер_Key'=>'Catalog_Партнеры','Склад_Key'=>'Catalog_Склады',
            'СкладОтправитель_Key'=>'Catalog_Склады','СкладПолучатель_Key'=>'Catalog_Склады','Номенклатура_Key'=>'Catalog_Номенклатура'];
        $target=static function($row,$field)use($map) {
            $ref=$row[$field]??null;
            if (!Report::isGuid($ref)||$ref==='00000000-0000-0000-0000-000000000000') return null;
            $type=str_replace('StandardODATA.','',(string)($row[$field.'_Type']??''));
            $set=str_starts_with($type,'Catalog_')?$type:($map[$field]??null);
            return $set?[$set,strtolower($ref)]:null;
        };
        $wanted=[];
        foreach ($rows as $row) foreach (array_keys($row) as $f) {
            $t=$target($row,$f); if ($t!==null&&!isset($this->names[$t[0]][$t[1]])) $wanted[$t[0]][$t[1]]=true;
        }
        foreach ($wanted as $set=>$refs) {
            try {
                $e=$this->entity($set);McpQuery::field($e,'Ref_Key');McpQuery::field($e,'Description');
                foreach (array_chunk(array_keys($refs),20) as $batch) {
                    $filter=implode(' or ',array_map(static fn($ref)=>'Ref_Key eq '.McpQuery::guid($ref),$batch));
                    $obj=$this->get($set,['select'=>['Ref_Key','Description'],'filter'=>$filter,'top'=>count($batch)]);
                    foreach ($obj['value']??$obj['d']['results']??[] as $r) {
                        $ref=strtolower((string)($r['Ref_Key']??''));
                        if (in_array($ref,$batch,true)&&is_string($r['Description']??null)) $this->names[$set][$ref]=$r['Description'];
                    }
                }
            } catch (\InvalidArgumentException|UpstreamError) { /* Original compact is best-effort only. */ }
        }
        return array_map(function($row)use($target) {
            $out=[];
            foreach ($row as $k=>$v) {
                if ($v===null||$v===''||$v==='00000000-0000-0000-0000-000000000000'||str_starts_with($k,'odata.')||str_contains($k,'@')||(is_string($v)&&str_starts_with($v,'0001-01-01T'))) continue;
                $out[$k]=$v;$t=$target($row,$k);
                if ($t!==null&&isset($this->names[$t[0]][$t[1]])) $out[preg_replace('/_Key$/D','',$k).'_Название']=$this->names[$t[0]][$t[1]];
            }
            return $out;
        },$rows);
    }

    /** Existing UPP virtual signatures, adapted into the same metadata/client path. */
    public function virtualDefinitions(string $name):array
    {
        $m=$this->metadata();
        $e=$m['entities'][$name]??null;
        if ($e===null||!in_array($e['class'],['accumulationRegister','accountingRegister'],true)) return [];
        $accounting=$e['class']==='accountingRegister';
        $base=$m['entities'][$name.'_RecordType']['properties']??$e['properties'];
        $out=[];
        foreach ($m['functions'] as [$fn,$params,$return]) {
            if (($params['bindingParameter']??'')!=='StandardODATA.'.$e['entityType'] ||
                !preg_match('/^Collection\(StandardODATA\.([^()]+)\)$/D',$return,$match)) continue;
            $expected=['bindingParameter'=>$params['bindingParameter'],'Condition'=>'Edm.String','Dimensions'=>'Edm.String'];
            foreach ($fn==='Balance'?['Period']:['StartPeriod','EndPeriod'] as $p) $expected[$p]='Edm.DateTime';
            if ($accounting) {
                $expected+=['AccountCondition'=>'Edm.String','ExtraDimensions'=>'Edm.String'];
                if ($fn==='Turnovers') $expected+=['BalancedAccountCondition'=>'Edm.String','BalancedExtraDimensions'=>'Edm.String'];
            }
            if (array_diff_assoc($expected,$params)!==[]||array_diff_assoc($params,$expected)!==[]) continue;
            $fields=$m['types'][$match[1]]['properties']??[];
            if ($fields===[]) continue;
            $filter=$base;
            if ($accounting && isset($fields['Account_Key'])) $filter['Account_Key']=$fields['Account_Key'];
            $dims=[];
            foreach (array_intersect_key($fields,$base) as $f=>$p) if (!str_ends_with($f,'_Type')&&!in_array($f,['Recorder','LineNumber','Period','Account_Key'],true)&&McpQuery::readable($p)) $dims[]=preg_replace('/_Key$/D','',$f);
            $out[$fn]=['fields'=>$fields,'filters'=>$filter,'dimensions'=>array_values(array_unique($dims)),'accounting'=>$accounting];
        }
        return $out;
    }

    public function readVirtual(array $a,bool $analytics=false):array
    {
        $name=$a['register'];$e=$this->entity($name);
        $def=$this->virtualDefinitions($name)[$a['function']]??null;
        if ($def===null) throw new \InvalidArgumentException('Функция не опубликована с поддерживаемой сигнатурой чтения.');
        $select=array_values(array_unique($a['select']));
        foreach ($select as $f) McpQuery::field(['properties'=>$def['fields']],$f);
        if (array_diff($a['dimensions']??[],$def['dimensions'])!==[]) throw new \InvalidArgumentException('Укажите dimensions из describe_entity.');
        $args=[]; if (!empty($a['dimensions'])) $args['Dimensions']=McpQuery::string(implode(',',$a['dimensions']));
        $end=$a['to'];
        if (!McpQuery::day($end)) throw new \InvalidArgumentException('Нужна дата YYYY-MM-DD.');
        if ($a['function']==='Balance') {
            if (isset($a['from'])) throw new \InvalidArgumentException('Balance: только to, начало дня.');
            $args['Period']="datetime'".$end."T00:00:00'";
        } else {
            $start=$a['from']??'';
            if (!McpQuery::day($start)||$start>$end) throw new \InvalidArgumentException('Укажите from/to.');
            $args['StartPeriod']="datetime'".$start."T00:00:00'";
            $args['EndPeriod']="datetime'".$end."T23:59:59'";
        }
        $parts=[];$accounts=[];
        foreach ($a['filters']??[] as $f) {
            $cond=McpQuery::condition(['properties'=>$def['filters']],$f,$this->metadata()['entities']);
            if ($def['accounting']&&$f['field']==='Account_Key') $accounts[]=$cond;else $parts[]=$cond;
        }
        foreach ($a['anyRefs']??[] as $field=>$refs) {
            if (!$analytics || $refs===[]) throw new \InvalidArgumentException('Пустой набор ссылок.');
            $terms=[];foreach ($refs as $ref) $terms[]=McpQuery::condition(['properties'=>$def['filters']],['field'=>$field,'op'=>'eq','value'=>$ref],$this->metadata()['entities']);
            $group='('.implode(' or ',$terms).')';
            if ($def['accounting']&&$field==='Account_Key') $accounts[]=$group;else $parts[]=$group;
        }
        if ($parts!==[]) $args['Condition']=McpQuery::string(implode(' and ',$parts));
        if ($accounts!==[]) $args['AccountCondition']=McpQuery::string(implode(' and ',$accounts));
        $cap=$analytics?$this->analyticsCap:$this->cap;
        $obj=$this->get($name,['select'=>$select,'top'=>$cap+1],null,$a['function'],$args);
        $rows=$obj['value']??$obj['d']['results']??null;
        if (!is_array($rows)||!array_is_list($rows)) throw new UpstreamError('response','1С');
        $capped=count($rows)>$cap||!empty($obj['@odata.nextLink'])||!empty($obj['odata.nextLink'])||!empty($obj['d']['__next'])||!empty($obj['__next']);
        $clean=[];
        if ($analytics&&$capped) throw new McpSelectionOverflow($name.'/'.$a['function']);
        foreach (array_slice($rows,0,$cap) as $row) {
            if (!is_array($row)) throw new UpstreamError('response','1С');
            $item=[];
            foreach ($select as $f) { if (!array_key_exists($f,$row)||($row[$f]!==null&&!is_scalar($row[$f]))) throw new UpstreamError('response','1С');$item[$f]=$row[$f]; }
            $clean[]=$item;
        }
        return ['rows'=>$clean,'capped'=>$capped,'limit'=>$cap,'select'=>$select,
            'entity'=>['entitySet'=>$name.'/'.$a['function'],'properties'=>$def['fields'],'navigations'=>$e['navigations']]];
    }
}

/** Complete analytical scan failed; never return a partial monetary total. */
final class McpSelectionOverflow extends \RuntimeException { public function __construct(string $source) {parent::__construct('Неполная выборка '.$source.'. Сузьте период/отбор или настройте лимит аналитического чтения.');} }

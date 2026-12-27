<?php
declare(strict_types=1);
namespace Sib\Management;

/**
 * Read tools ported from evilbruce666/1c-odata-mcp a97df1b (MIT).
 * See docs/upstream-read-coverage.md for each source and incomplete contract.
 * No natural-language routing, no static permission profiles, no write APIs.
 */
final class McpReadTools
{
    private const SALE=['Document_РеализацияТоваровУслуг','Document_РеализацияТоваровИУслуг'];
    private const PURCHASE=['Document_ПоступлениеТоваровУслуг','Document_ПоступлениеТоваровИУслуг','Document_ПриобретениеТоваровУслуг'];
    private const INVOICE=['Document_СчетНаОплатуПокупателю','Document_СчетПокупателю','Document_СчетНаОплатуКлиенту'];
    private const CP='Catalog_Контрагенты';
    private const ITEM='Catalog_Номенклатура';
    private const ORG='Catalog_Организации';
    private const CONTRACT='Catalog_ДоговорыКонтрагентов';
    private const WAREHOUSE='Catalog_Склады';
    private const USERS='Catalog_Пользователи';
    private const CHART='ChartOfAccounts_Хозрасчетный';
    private const LEDGER='AccountingRegister_Хозрасчетный';
    private const STOCK='AccumulationRegister_ТоварыНаСкладах';
    private array $catalogCache=[];
    public function __construct(private McpReader $reader) {}

    /** Exact tool names from upstream; single configured database, no "database" selector. */
    public static function definitions():array
    {
        $s=['type'=>'string'];$b=['type'=>'boolean'];$date=$s+['description'=>'YYYY-MM-DD'];
        $enum=static fn(array $v)=>['type'=>'string','enum'=>$v];
        $obj=static fn(array $p,array $r=[])=>['type'=>'object','properties'=>$p?:new \stdClass(),'required'=>$r,'additionalProperties'=>false];
        $refs=['type'=>'array','items'=>$s,'minItems'=>1,'maxItems'=>200];
        $page=['offset'=>['type'=>'integer','minimum'=>0,'maximum'=>100000],'pageSize'=>['type'=>'integer','minimum'=>1,'maximum'=>500,'description'=>'Размер страницы представления, не Excel.'],'limit'=>['type'=>'integer','minimum'=>1,'maximum'=>100000,'description'=>'Максимум строк всей таблицы, включая Excel. Не указывай для полной выборки.'],'snapshot'=>$s];
        $scope=['organization'=>$s,'from'=>$date,'to'=>$date];
        $sales=$scope+['counterpartyRef'=>$s,'contractRef'=>$s,'groupBy'=>$enum(['counterparty','month','contract','total'])]+$page;
        $catalog=['query'=>$s,'includeDeleted'=>$b]+$page;
        $history=$scope+['ref'=>$s]+$page;
        return [
            'read_system_health_check'=>['Проверить живой ответ метаданных 1С.', $obj([])],
            'read_system_list_databases'=>['Список настроенных баз: в модуле одна УПП, без адреса и секретов.', $obj([])],
            'read_system_data_freshness'=>['Свежесть основных документов: последние даты, будущие даты отдельно, число за 30 дней и непроведённые. Не проверка закрытия месяца.', $obj(['organization'=>$s])],
            'read_catalog_list_items'=>['Номенклатура: поиск всеми словами названия или артикула, папки, дерево групп, ссылка из результатов. Группы включают подгруппы.', $obj($catalog+['group'=>$s,'groups'=>$refs,'kind'=>$enum(['items','folders','all'])])],
            'read_catalog_list_warehouses'=>['Склады, в том числе без остатков, тип и путь папки; query часть названия.', $obj($catalog+['type'=>$s,'kind'=>$enum(['warehouses','folders','all'])])],
            'read_catalog_list_users'=>['Справочник пользователей 1С: имя, ссылка, доступные признаки состояния; нет кадровых данных. includeInactive=true показывает все записи.', $obj(['query'=>$s,'refs'=>$refs,'includeInactive'=>$b]+$page)],
            'read_counterparty_find_counterparty'=>['Найти контрагента по ИНН или словам названия. subjectKind: контрагент, группа, оба.', $obj(['query'=>$s,'subjectKind'=>$enum(['counterparty','group','all'])]+$page,['query'])],
            'read_counterparty_get_counterparty'=>['Карточка контрагента по ссылке из поиска: публичные реквизиты и роли договоров, без банковских и личных реквизитов.', $obj(['ref'=>$s],['ref'])],
            'read_counterparty_list_contracts'=>['Договоры контрагента с номером, датой, видом, организацией и валютой расчётов.', $obj(['counterpartyRef'=>$s,'organization'=>$s,'includeDeleted'=>$b]+$page,['counterpartyRef'])],
            'read_counterparty_get_customer_history'=>['Документы реализаций и счетов покупателя: проведённые и непроведённые, не финансовый итог.', $obj($history,['ref'])],
            'read_counterparty_get_supplier_history'=>['Документы поступления поставщика: проведённые и непроведённые, не финансовый итог.', $obj($history,['ref'])],
            'read_organization_get_organization_card'=>['Карточка организации: название, ОГРН и общие реквизиты, без идентификационных и банковских данных.', $obj(['organization'=>$s],['organization'])],
            'read_analytics_get_sales'=>['Продажи по проведённым документам реализации, сумма СуммаДокумента в валюте документа; не выручка по счёту 90, не управленческий регистр и не прибыль. При нескольких валютах отдельные итоги.', $obj($scope,['from','to'])],
            'read_analytics_get_sales_breakdown'=>['Суммы проведённых реализаций по покупателю, месяцу, договору или итогу. Валюты раздельно. Не регистр управленческих продаж.', $obj($sales,['from','to'])],
            'read_analytics_get_purchases_breakdown'=>['Суммы проведённых документов поступления по поставщику, месяцу или договору, валюты раздельно. Не фактический расход материалов и не закупки по регистру проекта.', $obj($sales,['from','to'])],
            'read_accounting_get_account_turnover'=>['Остатки и обороты бухгалтерского счёта или его субсчетов за период (регламентированный учёт). Суммы Дт/Кт отдельно. Без детализации по субконто.', $obj($scope+['account'=>$s]+$page,['account','from','to'])],
            'read_accounting_get_document_postings'=>['Проводки одного документа из Хозрасчетного: счета, сумма, активность. Субконто не гарантируются.', $obj(['entitySet'=>$s,'ref'=>$s]+$page,['entitySet','ref'])],
            'read_analytics_get_warehouse_stock'=>['Количество физического остатка ТоварыНаСкладах на конец asOf. По номенклатуре или номенклатуре и складу; без стоимости, резерва и ожидаемых поставок. Не суммировать разные единицы.', $obj(['asOf'=>$date,'warehouses'=>$refs,'groupBy'=>$enum(['item','warehouse']),'group'=>$s,'groups'=>$refs,'query'=>$s]+$page)],
        ];
    }

    private function entity(array $names):array
    {
        foreach ($names as $n) if (isset($this->reader->metadata()['entities'][$n])) return $this->reader->entity($n);
        throw new \InvalidArgumentException('Источник не опубликован: '.implode(', ',$names));
    }
    private static function fields(array $e,array $required,array $optional=[]):array
    {
        foreach ($required as $f) McpQuery::field($e,$f);
        return [...$required,...array_values(array_filter($optional,static fn($f)=>isset($e['properties'][$f])&&McpQuery::readable($e['properties'][$f])))];
    }
    private function eq(array $e,string $field,mixed $value,?string $type=null):string
    {
        return McpQuery::condition($e,['field'=>$field,'op'=>'eq','value'=>$value]+($type?['type'=>$type]:[]),$this->reader->metadata()['entities']);
    }
    private static function rows(array $r):array
    {
        $rows=$r['value']??$r['d']['results']??null;
        if (!is_array($rows)||!array_is_list($rows)) throw new UpstreamError('response','1С');
        return $rows;
    }
    private static function text(string $s):string
    {
        return str_replace('ё','е',mb_strtolower(trim($s)));
    }
    private static function fold(string $s):string
    {
        return strtr(self::text($s),['a'=>'а','c'=>'с','e'=>'е','o'=>'о','p'=>'р','x'=>'х','y'=>'у','k'=>'к','m'=>'м','t'=>'т','b'=>'в','h'=>'н']);
    }
    /** Upstream inventory.ts words and literal-first matching. */
    private static function matches(string $text,string $query,bool $fold=false):bool
    {
        $normalize=$fold?[self::class,'fold']:[self::class,'text'];
        foreach (preg_split('/\s+/u',$normalize($query),-1,PREG_SPLIT_NO_EMPTY)?:[] as $word) if (!str_contains($normalize($text),$word)) return false;
        return true;
    }
    private static function found(array $rows,string $source,array $numbers=[],string $note='',array $summary=[]):array
    {
        $fields=[];
        foreach ($rows as $r) foreach (array_keys($r) as $f) $fields[$f]=true;
        $properties=[];
        foreach (array_keys($fields) as $field) $properties[$field]=['type'=>in_array($field,$numbers,true)?'Edm.Decimal':'Edm.String'];
        return ['found'=>['rows'=>array_values($rows),'capped'=>false,'select'=>array_keys($fields),'entity'=>['entitySet'=>$source,'properties'=>$properties]],
            'note'=>$note,'summary'=>$summary];
    }
    private function wholeCatalog(string $set,array $fields):array
    {
        $key=$set.'|'.implode(',',$fields);
        return $this->catalogCache[$key]??=$this->reader->aggregateRows($set,['select'=>$fields]);
    }
    /** Upstream names.ts / accounting.ts: read selected references in batches. */
    private function names(string $set,array $refs):array
    {
        if (!$refs||!isset($this->reader->metadata()['entities'][$set])) return [];
        $e=$this->reader->entity($set);$fields=self::fields($e,['Ref_Key','Description']);
        $out=[];
        foreach (array_chunk(array_values(array_unique(array_filter($refs,static fn($x)=>Report::isGuid($x)&&$x!=='00000000-0000-0000-0000-000000000000'))),20) as $batch) {
            $filter=implode(' or ',array_map(fn($ref)=>$this->eq($e,'Ref_Key',$ref),$batch));
            foreach ($this->reader->aggregateRows($set,['select'=>$fields,'filter'=>$filter]) as $r) $out[$r['Ref_Key']]=$r['Description'];
        }
        return $out;
    }

    private function catalog(string $set,array $a):array
    {
        $e=$this->entity([$set]);
        $fields=self::fields($e,['Ref_Key','Description'],match($set) {
            self::ITEM=>['Code','Article','Артикул','Parent_Key','IsFolder','DeletionMark','ВестиУчетПоХарактеристикам','БазоваяЕдиницаИзмерения_Key'],
            self::WAREHOUSE=>['Parent_Key','IsFolder','DeletionMark','ТипСклада','ВидСклада','ТипЦенРозничнойТорговли_Key','РозничныйВидЦены_Key'],
            self::USERS=>['DeletionMark','Недействителен','Служебный','IsFolder','Подразделение_Key'],
        });
        $all=$this->wholeCatalog($set,$fields);$parents=[];
        foreach ($all as $row) if (!empty($row['IsFolder'])) $parents[$row['Ref_Key']]=$row;
        $path=function($ref)use($parents):string {
            $seen=[];$parts=[];
            while (isset($parents[$ref])&&!isset($seen[$ref])) {
                $seen[$ref]=true;array_unshift($parts,$parents[$ref]['Description']);$ref=$parents[$ref]['Parent_Key']??'';
            }
            return implode('/',$parts);
        };
        $wanted=[];
        foreach (array_filter(array_merge(isset($a['group'])?[$a['group']]:[],$a['groups']??[])) as $group) {
            $found=array_filter($parents,static fn($r)=>$r['Ref_Key']===$group||self::text($r['Description'])===self::text($group)||self::text($path($r['Ref_Key']))===self::text($group));
            if (count($found)!==1) throw new \InvalidArgumentException('Группа не найдена или неоднозначна; используйте ссылку папки.');
            $wanted[]=array_key_first($found);
        }
        $subset=static function($ref)use($parents,$wanted):bool {
            if (!$wanted) return true;$seen=[];
            while ($ref&&!isset($seen[$ref])) {
                if (in_array($ref,$wanted,true)) return true;
                $seen[$ref]=true;$ref=$parents[$ref]['Parent_Key']??'';
            }
            return false;
        };
        $visible=[];$requestedRefs=$a['refs']??[];
        foreach ($all as $row) {
            $folder=($row['IsFolder']??false)===true;
            $kind=$a['kind']??($set===self::WAREHOUSE?'warehouses':'items');
            if ($kind!=='all' && ($kind==='folders')!==$folder) continue;
            if ($set===self::USERS) {
                if ($requestedRefs && !in_array($row['Ref_Key'],$requestedRefs,true)) continue;
                if (!$requestedRefs && empty($a['includeInactive']) && (!empty($row['Недействителен'])||!empty($row['Служебный'])||!empty($row['DeletionMark']))) continue;
            } elseif (empty($a['includeDeleted'])&&!empty($row['DeletionMark'])) continue;
            if (!$subset($row['Parent_Key']??'')) continue;
            if (isset($a['type'])&&($row['ТипСклада']??$row['ВидСклада']??null)!==$a['type']) continue;
            $row['path']=$path($row['Parent_Key']??'');$visible[]=$row;
        }
        $note='Справочник прочитан полностью.';
        if (isset($a['query'])) {
            $q=$a['query'];$match=static fn($r,$fold)=>self::matches($r['Description'],$q,$fold)||($set===self::ITEM&&self::matches((string)($r['Артикул']??$r['Article']??''),$q,$fold));
            $literal=array_values(array_filter($visible,static fn($r)=>$match($r,false)));
            if (!$literal) {$literal=array_values(array_filter($visible,static fn($r)=>$match($r,true)));if($literal)$note.=' Совпадения с похожими буквами кириллицы и латиницы.';}
            $visible=$literal;
        }
        usort($visible,static fn($x,$y)=>strcmp(self::text($x['Description']),self::text($y['Description']))?:strcmp($x['Ref_Key'],$y['Ref_Key']));
        $missing=$requestedRefs?array_values(array_diff($requestedRefs,array_column($visible,'Ref_Key'))):[];
        return self::found($visible,$set,[],$note,$missing?['missing'=>$missing]:[]);
    }

    private function cpFind(array $a):array
    {
        $e=$this->entity([self::CP]);
        $kind=$a['subjectKind']??'counterparty';
        $fields=self::fields($e,['Ref_Key','Description'],['Code','ИНН','КПП','НаименованиеПолное','IsFolder','Parent_Key','DeletionMark','Покупатель','Поставщик']);
        $q=trim($a['query']);if($q==='') throw new \InvalidArgumentException('Укажите название или ИНН.');
        if (preg_match('/^\d{10}(?:\d{2})?$/D',$q)) {
            if (($e['properties']['ИНН']['type']??null)!=='Edm.String') throw new \InvalidArgumentException('Поле ИНН не опубликовано.');
            // User-supplied lookup only; identifier is not sent back in tool output.
            $parts=['ИНН eq '.McpQuery::string($q)];
        }
        else $parts=array_map(static fn($w)=>McpQuery::contains('Description',$w),preg_split('/\s+/u',$q,-1,PREG_SPLIT_NO_EMPTY));
        if ($kind!=='all') $parts[]=$this->eq($e,'IsFolder',$kind==='group');
        $rows=$this->reader->aggregateRows(self::CP,['select'=>$fields,'filter'=>implode(' and ',$parts)]);
        return self::found($rows,self::CP,[],'Совпадения по справочнику; роли Покупатель/Поставщик — поля УПП, а не сальдо.');
    }
    private function card(string $set,string $ref):array
    {
        $e=$this->entity([$set]);
        $fields=self::fields($e,['Ref_Key','Description'],['Code','ИНН','КПП','ОГРН','НаименованиеПолное','НаименованиеСокращенное','ЮрФизЛицо','Покупатель','Поставщик','СтранаРегистрации_Key','DeletionMark']);
        $rows=$this->reader->aggregateRows($set,['select'=>$fields,'filter'=>$this->eq($e,'Ref_Key',$ref)]);
        return self::found($rows,$set,[],'Общие реквизиты справочника; контакты, персональные и банковские реквизиты не включены.');
    }
    private function contracts(array $a):array
    {
        $e=$this->entity([self::CONTRACT]);
        $fields=self::fields($e,['Ref_Key','Description','Owner_Key'],['ВидДоговора','Дата','Номер','СрокДействия','Организация_Key','ВалютаВзаиморасчетов_Key','DeletionMark','ВедениеВзаиморасчетов','РасчетыВУсловныхЕдиницах']);
        $parts=[$this->eq($e,'Owner_Key',$a['counterpartyRef'])];
        if (isset($a['organization'])) $parts[]=$this->eq($e,'Организация_Key',$a['organization']);
        if (empty($a['includeDeleted'])) $parts[]=$this->eq($e,'DeletionMark',false);
        $rows=$this->reader->aggregateRows(self::CONTRACT,['select'=>$fields,'filter'=>implode(' and ',$parts)]);
        return self::found($this->reader->compact($rows),self::CONTRACT,[],'Договоры по справочнику; статус закрытия, если не опубликован, не выводится.');
    }
    private function docConditions(array $e,array $a,bool $posted):array
    {
        $parts=[];
        if ($posted) $parts[]=$this->eq($e,'Posted',true);
        if (isset($a['organization'])) $parts[]=$this->eq($e,'Организация_Key',$a['organization']);
        if (isset($a['counterpartyRef'])||isset($a['ref'])) {
            $ref=$a['counterpartyRef']??$a['ref'];
            $parts[]=isset($e['properties']['Контрагент_Key'])?$this->eq($e,'Контрагент_Key',$ref):$this->eq($e,'Контрагент',$ref,self::CP);
        }
        if (isset($a['contractRef'])) $parts[]=$this->eq($e,'ДоговорКонтрагента_Key',$a['contractRef']);
        return $parts;
    }
    /** Upstream sales.ts: count posted documents, group by customer/month/contract. Monetary arithmetic in cents. */
    private function sales(array $a,bool $purchase):array
    {
        $e=$this->entity($purchase?self::PURCHASE:self::SALE);
        $group=$a['groupBy']??'counterparty';
        $fields=self::fields($e,['Ref_Key','Date','СуммаДокумента','ВалютаДокумента_Key'],match($group) {
            'counterparty'=>['Контрагент_Key'],'contract'=>['ДоговорКонтрагента_Key'],default=>[]
        });
        if ($group==='counterparty') self::fields($e,['Контрагент_Key']);
        if ($group==='contract') self::fields($e,['ДоговорКонтрагента_Key']);
        $data=$this->reader->collectDocuments($e['entitySet'],$fields,$this->docConditions($e,$a,true),$a['from'],$a['to']);
        $groups=[];$totals=[];$seen=[];
        foreach ($data['rows'] as $r) {
            if (!isset($r['Ref_Key'],$r['Date'],$r['СуммаДокумента'],$r['ВалютаДокумента_Key'])||isset($seen[$r['Ref_Key']])) throw new UpstreamError('response','1С');
            $seen[$r['Ref_Key']]=true;
            $label=match($group) {'counterparty'=>$r['Контрагент_Key'],'contract'=>$r['ДоговорКонтрагента_Key'],'month'=>substr($r['Date'],0,7),default=>'ИТОГО'};
            $currency=$r['ВалютаДокумента_Key'];if (!Report::isGuid($currency)||$currency==='00000000-0000-0000-0000-000000000000') throw new \InvalidArgumentException('В документе отсутствует валюта; денежный итог не рассчитан.');
            $key=$currency.'|'.$label;$c=self::cents($r['СуммаДокумента']);
            $groups[$key]??=['group'=>$label,'currencyRef'=>$currency,'documents'=>0,'cents'=>'0'];
            $groups[$key]['documents']++;$groups[$key]['cents']=bcadd($groups[$key]['cents'],$c,0);
            $totals[$currency]=bcadd($totals[$currency]??'0',$c,0);
        }
        $currencyNames=$this->names('Catalog_Валюты',array_keys($totals));
        $names=match($group) {'counterparty'=>$this->names(self::CP,array_column($groups,'group')),'contract'=>$this->names(self::CONTRACT,array_column($groups,'group')),default=>[]};
        $rows=[];foreach ($groups as $g) {$g['label']=$names[$g['group']]??$g['group'];$g['currency']=$currencyNames[$g['currencyRef']]??$g['currencyRef'];$g['sum']=bcdiv($g['cents'],'100',2);unset($g['cents']);$rows[]=$g;}
        usort($rows,static fn($a,$b)=>strcmp($a['currencyRef'],$b['currencyRef'])?:bccomp($b['sum'],$a['sum'],2)?:strcmp($a['label'],$b['label']));
        $byCurrency=[];foreach ($totals as $key=>$c) $byCurrency[]=['currencyRef'=>$key,'currency'=>$currencyNames[$key]??$key,'sum'=>bcdiv($c,'100',2)];
        return self::found($rows,$e['entitySet'],['documents','sum'],'СуммаДокумента проведённых документов; не сумма бухгалтерской выручки или закупок по регистру. Валюты не суммируются.',
            ['documents'=>count($seen),'totalsByCurrency'=>$byCurrency,'scan'=>['rowsScanned'=>count($seen),'windows'=>$data['windows']]]);
    }
    private static function cents(mixed $v):string
    {
        if (!is_numeric($v)||!preg_match('/^-?\d+(?:\.\d+)?$/D',(string)$v)) throw new UpstreamError('response','1С');
        $scaled=bcmul((string)$v,'100',8);
        return bcadd($scaled,str_starts_with($scaled,'-')?'-0.5':'0.5',0);
    }
    private function history(array $a,bool $purchase):array
    {
        $sets=$purchase?[self::PURCHASE]:[self::SALE,self::INVOICE];$rows=[];$used=[];
        foreach ($sets as $candidates) {
            $available=array_values(array_intersect($candidates,array_keys($this->reader->metadata()['entities'])));
            if (!$available) continue;
            $e=$this->entity($available);$set=$e['entitySet'];$used[]=$set;
            $select=self::fields($e,['Ref_Key','Date','Number','Posted'],['DeletionMark','СуммаДокумента','ВалютаДокумента_Key','Организация_Key','ДоговорКонтрагента_Key']);
            $parts=$this->docConditions($e,$a,false);
            if (isset($a['from'],$a['to'])) $part=$this->reader->collectDocuments($set,$select,$parts,$a['from'],$a['to'])['rows'];
            else {
                foreach (['from'=>'ge','to'=>'le'] as $k=>$op) if(isset($a[$k])) $parts[]=McpQuery::condition($e,['field'=>'Date','op'=>$op,'value'=>$a[$k]],[]);
                $part=$this->reader->aggregateRows($set,['select'=>$select,'filter'=>implode(' and ',$parts),'orderby'=>'Date desc']);
            }
            foreach ($part as $row) $rows[]=['entitySet'=>$set]+$row;
            if (count($rows)>$this->reader->analyticsLimit()) throw new McpSelectionOverflow($set);
        }
        if (!$used) throw new \InvalidArgumentException('Виды документов истории не опубликованы.');
        usort($rows,static fn($a,$b)=>strcmp($b['Date'],$a['Date'])?:strcmp($a['Ref_Key'],$b['Ref_Key']));
        return self::found($rows,implode(', ',$used),['СуммаДокумента'],'История документов; включает непроведённые и помеченные. Не финансовый итог.');
    }

    /** Upstream registers.ts: resolve exact account or subaccounts, sum six columns independently. */
    private function turnover(array $a):array
    {
        $e=$this->entity([self::CHART]);$fields=self::fields($e,['Ref_Key','Code','Description'],['Parent_Key','DeletionMark']);
        $code=trim($a['account']);if (!preg_match('/^[\pL\pN]+(?:\.[\pL\pN]+)*$/uD',$code)) throw new \InvalidArgumentException('Некорректный код счёта.');
        $all=$this->wholeCatalog(self::CHART,$fields);
        $selected=array_values(array_filter($all,static fn($x)=>$x['Code']===$code||str_starts_with($x['Code'],$code.'.')));
        if (!$selected) throw new \InvalidArgumentException('Счёт не найден.');
        // Select leaf accounts only; parent and child balances must not be added twice.
        $parent=array_filter(array_column($selected,'Parent_Key'));
        $selected=array_values(array_filter($selected,static fn($r)=>!in_array($r['Ref_Key'],$parent,true)));
        $map=array_column($selected,null,'Ref_Key');$rows=[];
        $amounts=['СуммаOpeningBalanceDr','СуммаOpeningBalanceCr','СуммаTurnoverDr','СуммаTurnoverCr','СуммаClosingBalanceDr','СуммаClosingBalanceCr'];
        $totals=array_fill_keys($amounts,'0');
        foreach (array_chunk(array_keys($map),10) as $refs) {
            $params=['register'=>self::LEDGER,'function'=>'BalanceAndTurnovers','from'=>$a['from'],'to'=>$a['to'],'dimensions'=>['Организация'],
                'select'=>['Account_Key','Организация_Key',...$amounts],'anyRefs'=>['Account_Key'=>$refs]];
            if (isset($a['organization'])) $params['filters']=[['field'=>'Организация_Key','op'=>'eq','value'=>$a['organization']]];
            $data=$this->reader->readVirtual($params,true)['rows'];
            foreach ($data as $r) {
                $ref=$r['Account_Key'];if(!isset($map[$ref])||!in_array($ref,$refs,true)||(isset($a['organization'])&&$r['Организация_Key']!==$a['organization'])) throw new UpstreamError('scope_mismatch','1С');
                $key=$ref.'|'.$r['Организация_Key'];
                $rows[$key]??=['account'=>$map[$ref]['Code'],'description'=>$map[$ref]['Description'],'Account_Key'=>$ref,'Организация_Key'=>$r['Организация_Key']]+array_fill_keys($amounts,'0');
                foreach ($amounts as $f) {$c=self::cents($r[$f]);$rows[$key][$f]=bcadd($rows[$key][$f],$c,0);$totals[$f]=bcadd($totals[$f],$c,0);}
            }
        }
        $consistent=bccomp(bcsub(bcadd(bcsub($totals[$amounts[0]],$totals[$amounts[1]],0),$totals[$amounts[2]],0),$totals[$amounts[3]],0),bcsub($totals[$amounts[4]],$totals[$amounts[5]],0),0)===0;
        foreach ($rows as &$r) foreach($amounts as $f) $r[$f]=bcdiv($r[$f],'100',2);unset($r);
        foreach ($amounts as $f) $totals[$f]=bcdiv($totals[$f],'100',2);
        return self::found(array_values($rows),self::LEDGER.'/BalanceAndTurnovers',$amounts,
            'Сальдо и обороты по счетам/организациям, без субконто. Не развёрнутая ОСВ по контрагентам. Пустая выборка не подтверждает денежный ноль.',
            ['totals'=>$rows?$totals:null,'consistent'=>$rows?$consistent:null]);
    }
    private function postings(array $a):array
    {
        $doc=$this->reader->entity($a['entitySet']);
        if ($doc['class']!=='document') throw new \InvalidArgumentException('Нужен тип документа.');
        $e=$this->reader->flatRegister(self::LEDGER);
        $fields=self::fields($e,['Recorder','Recorder_Type','Period','LineNumber','Active','AccountDr_Key','AccountCr_Key','Сумма'],['Организация_Key','Содержание','ВалютнаяСуммаDr','ВалютнаяСуммаCr','КоличествоDr','КоличествоCr']);
        $conditions=[$this->eq($e,'Recorder',$a['ref'],$a['entitySet'])];
        // Composite Recorder_Type is explicit; never match a GUID of another document type.
        $data=$this->reader->aggregateRows($e['entitySet'],['select'=>$fields,'filter'=>implode(' and ',$conditions)]);
        $chart=$this->wholeCatalog(self::CHART,self::fields($this->entity([self::CHART]),['Ref_Key','Code','Description']));$map=array_column($chart,null,'Ref_Key');
        $debit='0';$credit='0';
        foreach ($data as &$r) {
            if (strtolower((string)$r['Recorder'])!==strtolower($a['ref'])||!in_array($r['Recorder_Type'],[$a['entitySet'],'StandardODATA.'.$a['entitySet']],true)) throw new UpstreamError('scope_mismatch','1С');
            $r['Дебет']=$map[$r['AccountDr_Key']]['Code']??$r['AccountDr_Key'];$r['Кредит']=$map[$r['AccountCr_Key']]['Code']??$r['AccountCr_Key'];
            if ($r['Active']===true) {
                if (isset($map[$r['AccountDr_Key']])) $debit=bcadd($debit,self::cents($r['Сумма']),0);
                if (isset($map[$r['AccountCr_Key']])) $credit=bcadd($credit,self::cents($r['Сумма']),0);
            }
        }unset($r);
        usort($data,static fn($x,$y)=>(int)$x['LineNumber']<=>(int)$y['LineNumber']);
        return self::found($data,$e['entitySet'],['Сумма','ВалютнаяСуммаDr','ВалютнаяСуммаCr','КоличествоDr','КоличествоCr'],'Проводки регистра. Субконто плоских записей не опубликованы; не означают пустую аналитику.',
            ['postingsCount'=>count($data),'debitTotal'=>bcdiv($debit,'100',2),'creditTotal'=>bcdiv($credit,'100',2)]);
    }
    private function stock(array $a,\DateTimeImmutable $today):array
    {
        $asOf=$a['asOf']??$today->format('Y-m-d');if(!McpQuery::day($asOf)) throw new \InvalidArgumentException('Нужна дата YYYY-MM-DD.');
        $end=(new \DateTimeImmutable($asOf))->modify('+1 day')->format('Y-m-d');
        $dimensions=['Номенклатура'];$select=['Номенклатура_Key','КоличествоBalance'];
        if (($a['groupBy']??'item')==='warehouse'||!empty($a['warehouses'])) {$dimensions[]='Склад';$select[]='Склад_Key';}
        $items=null;
        if (isset($a['query'])||isset($a['group'])||isset($a['groups'])) {
            $items=array_column($this->catalog(self::ITEM,array_intersect_key($a,array_flip(['query','group','groups'])) )['found']['rows'],'Ref_Key');
            if (!$items) return self::found([],self::STOCK.'/Balance',[],'Номенклатура по отбору не найдена.');
        }
        $batches=$items?array_chunk($items,20):[null];$groups=[];$warehouses=$a['warehouses']??[];
        foreach ($batches as $batch) {
            $params=['register'=>self::STOCK,'function'=>'Balance','to'=>$end,'dimensions'=>$dimensions,'select'=>$select];
            if($batch)$params['anyRefs']['Номенклатура_Key']=$batch;
            if($warehouses)$params['anyRefs']['Склад_Key']=$warehouses;
            foreach ($this->reader->readVirtual($params,true)['rows'] as $r) {
                $key=$r['Номенклатура_Key'].(($a['groupBy']??'item')==='warehouse'?'|'.$r['Склад_Key']:'');
                $groups[$key]??=array_intersect_key($r,array_flip(($a['groupBy']??'item')==='warehouse'?['Номенклатура_Key','Склад_Key']:['Номенклатура_Key']))+['КоличествоBalance'=>'0'];
                if (!is_numeric($r['КоличествоBalance'])||!preg_match('/^-?\d+(?:\.\d+)?$/D',(string)$r['КоличествоBalance'])) throw new UpstreamError('response','1С');
                $groups[$key]['КоличествоBalance']=bcadd($groups[$key]['КоличествоBalance'],(string)$r['КоличествоBalance'],6);
            }
        }
        $names=$this->names(self::ITEM,array_column($groups,'Номенклатура_Key'));$warehouseNames=$this->names(self::WAREHOUSE,array_column($groups,'Склад_Key'));
        foreach($groups as &$r){$r['Номенклатура']=$names[$r['Номенклатура_Key']]??$r['Номенклатура_Key'];if(isset($r['Склад_Key']))$r['Склад']=$warehouseNames[$r['Склад_Key']]??$r['Склад_Key'];}unset($r);
        return self::found(array_values($groups),self::STOCK.'/Balance',['КоличествоBalance'],'Физический остаток без стоимости/резерва. Количества разных позиций не складываются.',['asOf'=>$asOf]);
    }
    private function freshness(array $a,\DateTimeImmutable $today):array
    {
        $end=$today->format('Y-m-d');$start=$today->modify('-29 days')->format('Y-m-d');
        $sets=[self::SALE,self::PURCHASE,['Document_ПлатежноеПоручениеВходящее'],['Document_ПлатежноеПоручениеИсходящее'],['Document_ПриходныйКассовыйОрдер'],['Document_РасходныйКассовыйОрдер'],['Document_СчетФактураВыданный'],['Document_ОтчетКомитентуОПродажах']];
        $rows=[];$failed=[];
        foreach($sets as $candidates) {
            try {
                $e=$this->entity($candidates);$set=$e['entitySet'];$fields=self::fields($e,['Date','Number','Posted','DeletionMark']);
                $parts=$this->docConditions($e,$a,false);$parts[]=$this->eq($e,'DeletionMark',false);
                $f=implode(' and ',$parts);
                $newest=self::rows($this->reader->get($set,['select'=>['Date','Number'],'filter'=>$f,'orderby'=>'Date desc,Ref_Key asc','top'=>1]))[0]??null;
                $future=$newest&&substr($newest['Date'],0,10)>$end;
                $last=$future?(self::rows($this->reader->get($set,['select'=>['Date','Number'],'filter'=>$f." and Date le datetime'{$end}T23:59:59'",'orderby'=>'Date desc,Ref_Key asc','top'=>1]))[0]??null):$newest;
                $window=$last&&substr($last['Date'],0,10)>=$start?$this->reader->collectDocuments($set,['Ref_Key','Date','Posted'],$parts,$start,$end)['rows']:[];
                $rows[]=['entitySet'=>$set,'lastDate'=>$last['Date']??null,'lastNumber'=>$last['Number']??null,'futureDatedUntil'=>$future?$newest['Date']:null,
                    'countInWindow'=>count($window),'unpostedInWindow'=>count(array_filter($window,static fn($r)=>$r['Posted']!==true))];
            } catch (\InvalidArgumentException|UpstreamError|McpSelectionOverflow $e) {$failed[]=['entitySet'=>$candidates[0],'message'=>$e->getMessage()];}
        }
        return self::found($rows,'data_freshness',['countInWindow','unpostedInWindow'],'Свежесть документов, не признак полноты учёта. Последний закрытый месяц в УПП не определён.',['asOf'=>$end,'windowDays'=>30,'unavailable'=>$failed]);
    }

    public function execute(string $name,array $a,\DateTimeImmutable $today):array
    {
        return match($name) {
            'read_system_health_check'=>['status'=>'ok','entities'=>count($this->reader->metadata(true)['entities']),'readOnly'=>true],
            'read_system_list_databases'=>['status'=>'ok','databases'=>[['name'=>'УПП','readOnly'=>true]]],
            'read_system_data_freshness'=>$this->freshness($a,$today),
            'read_catalog_list_items'=>$this->catalog(self::ITEM,$a),
            'read_catalog_list_warehouses'=>$this->catalog(self::WAREHOUSE,$a),
            'read_catalog_list_users'=>$this->catalog(self::USERS,$a),
            'read_counterparty_find_counterparty'=>$this->cpFind($a),
            'read_counterparty_get_counterparty'=>$this->card(self::CP,$a['ref']),
            'read_counterparty_list_contracts'=>$this->contracts($a),
            'read_organization_get_organization_card'=>$this->card(self::ORG,$a['organization']),
            'read_counterparty_get_customer_history'=>$this->history($a,false),
            'read_counterparty_get_supplier_history'=>$this->history($a,true),
            'read_analytics_get_sales'=>$this->sales(['groupBy'=>'total']+$a,false),
            'read_analytics_get_sales_breakdown'=>$this->sales($a,false),
            'read_analytics_get_purchases_breakdown'=>$this->sales($a,true),
            'read_accounting_get_account_turnover'=>$this->turnover($a),
            'read_accounting_get_document_postings'=>$this->postings($a),
            'read_analytics_get_warehouse_stock'=>$this->stock($a,$today),
            default=>['status'=>'unknown_tool'],
        };
    }
}

<?php
declare(strict_types=1);
namespace Sib\Management;

/** Port of upstream meta.ts, read-register.ts, documents.ts and _shared.ts.
 * MCP names use underscores at the OpenAI function-calling transport boundary.
 * Existing verified UPP templates and XLSX are isolated extensions; not used by generic readers.
 */
final class McpToolAdapter
{
    private array $refs=[];
    private array $ids=[];
    private array $refTypes=[];
    private McpReadTools $readTools;
    private ?McpUppVerified $verified;
    private array $tables=[];
    private ?array $attachment=null;
    private const PAGE_BYTES=10000;
    public function __construct(private McpReader $reader,?OData $legacy=null) {
        $this->readTools=new McpReadTools($reader);
        $this->verified=$legacy===null?null:new McpUppVerified($legacy);
    }
    public function restoreReferences(array $refs):void {
        foreach (array_slice($refs,-35,null,true) as $token=>$entry) {
            $guid=is_array($entry)?($entry['guid']??null):$entry;
            $type=is_array($entry)?($entry['type']??null):null;
            if (is_string($token)&&preg_match('/^ref_[a-f0-9]{12}$/D',$token)&&Report::isGuid($guid)) {
                $guid=strtolower($guid);$this->refs[$token]=$guid;$this->ids[$guid]=$token;
                if (is_string($type)&&self::isReferenceType($type)) $this->refTypes[$token]=$type;
            }
        }
    }
    public function retainedReferences(string $context):array {
        $chosen=[];foreach ($this->refs as $ref=>$guid) if (str_contains($context,$ref)) $chosen[$ref]=$guid;
        $out=[];
        foreach (array_slice($chosen+array_slice($this->refs,-25,null,true),0,35,true) as $token=>$guid) {
            $entry=isset($this->refTypes[$token])&&is_string($this->refTypes[$token])
                ?['guid'=>$guid,'type'=>$this->refTypes[$token]]:$guid;
            if (strlen(self::json($out+[$token=>$entry]))>2800) continue;
            $out[$token]=$entry;
        }
        return $out;
    }
    public function attachment():?array { return $this->attachment; }
    public function definitions():array
    {
        $s=['type'=>'string'];
        $b=['type'=>'boolean'];
        $n=['type'=>'number'];
        $i=static fn($max,$min=0)=>['type'=>'integer','minimum'=>$min,'maximum'=>$max];
        $enum=static fn($v)=>['type'=>'string','enum'=>$v];
        $obj=static fn($props,$required=[])=>['type'=>'object','properties'=>$props,'required'=>$required,'additionalProperties'=>false];
        $lst=static fn($item,$max,$min=0)=>['type'=>'array','items'=>$item,'minItems'=>$min,'maxItems'=>$max];
        $filter=$obj(['field'=>$s,'op'=>$enum(McpQuery::OPS)+['description'=>'Для составной ссылки только eq/ne, не contains.'],'value'=>['anyOf'=>[$s,$n,$b],'description'=>'Для ссылок используй ref_… из справочника или документа.'],'type'=>$s+['description'=>'Для составной ссылки — имя EntitySet, например Catalog_Контрагенты. Не нужно, если тип установлен источником ref_…; не угадывай тип.']],['field','op','value']);
        $page=['offset'=>$i(10000),'limit'=>$i(500,1),'snapshot'=>$s];
        $dataPage=['offset'=>$i(10000),'pageSize'=>$i(500,1)+['description'=>'Размер страницы представления в ИИ. Не ограничивает Excel.'], 'limit'=>$i(100000,1)+['description'=>'Максимум строк всей результирующей таблицы, включая Excel. Не указывай для полной выборки.'],'snapshot'=>$s];
        $org=$s+['description'=>'Точное имя или ref_… организации, когда пользователь задал отбор. Не опускай заданный отбор.'];
        $rows=['select'=>$lst($s,30,1),'filters'=>$lst($filter,10),'orderBy'=>$s,'descending'=>$b,'compact'=>$b]+$dataPage;
        $list= [
            'read_system_list_organizations'=>['Организации базы, имена и ссылки.', $obj([])],
            'read_schema_list_entities'=>['Карта опубликованных объектов 1С. Фильтры class/search; nextOffset для продолжения.',
                $obj(['class'=>$enum(['catalog','document','accumulationRegister','accountingRegister','informationRegister','calculationRegister','enum','chartOfAccounts']),'search'=>$s]+$page)],
            'read_schema_describe_entity'=>['Техническое имя из list_entities. Поля, ключи, связи. Если показаны virtualFunctions, вызови с function для их полей и dimensions. При nextOffset продолжи с offset.',
                $obj(['entitySet'=>$s,'function'=>$enum(['Balance','Turnovers','BalanceAndTurnovers'])]+$page,['entitySet'])],
            'read_schema_read_catalog'=>['Строки опубликованного справочника (в УПП также план счетов). Явный select из describe_entity, filters, orderBy; помеченные на удаление скрыты по умолчанию. Ссылки — ref_... из ответов.',
                $obj(['catalog'=>$s,'includeDeleted'=>$b,'query'=>$s]+$rows,['catalog','select'])],
            'read_schema_read_register'=>['Строки любого опубликованного регистра, автоматически _RecordType если есть. Укажи select и filters по схеме. organization — имя или ссылка организации, from/to по Period. Это движения, не бухгалтерские итоги; не складывай их как итог. truncated без nextOffset означает неполную выборку.',
                $obj(['register'=>$s,'organization'=>['anyOf'=>[$org,['type'=>'null']],'description'=>'Обязательный явный выбор: название/ref_… из запроса или null при отсутствии отбора по организации. null не означает автоматическое наследование.'],'from'=>$s,'to'=>$s]+$rows,['register','select','organization'])],
            'read_document_search_documents'=>['Найти документы опубликованного entitySet или kind (sales, purchases, customer_invoices, bank, cash, vat_invoices, warehouse, prices, orders, payment_requests). Даты, номер, организация, контрагент, проведение, суммы. По результату entitySet/ref прочитай документ.',
                $obj(['entitySet'=>$s,'kind'=>$enum(['sales','purchases','customer_invoices','bank','cash','vat_invoices','warehouse','prices','orders','payment_requests']),'number'=>$s,'from'=>$s,'to'=>$s,'organization'=>$org,'counterpartyRef'=>$s,'responsibleRef'=>$s,'postedOnly'=>$b,'minAmount'=>$n,'maxAmount'=>$n,'purposeContains'=>$s,'commentContains'=>$s,'operationKind'=>$s]+$dataPage)],
            'read_document_get_document'=>['Документ по entitySet и ref из поиска. table — имя табличной части, pageSize/offset — страницы, limit ограничивает результат. Двоичные и секретные поля исключены.',
                $obj(['entitySet'=>$s,'ref'=>$s,'table'=>$s,'compact'=>$b]+$dataPage,['entitySet','ref'])],
            'upp_read_virtual'=>['УПП: прямое чтение опубликованной Balance/Turnovers/BalanceAndTurnovers, поля и dimensions из describe_entity. Даты from/to (Balance только to, начало дня). Это прямые данные, не штатный проверенный отчёт.',
                $obj(['register'=>$s,'function'=>$enum(['Balance','Turnovers','BalanceAndTurnovers']),'dimensions'=>$lst($s,30),'from'=>$s,'to'=>$s]+$rows,['register','function','to','select'])],
            'export_excel'=>['Выгрузи локальные таблицы текущей задачи (table_ids). Таблица уже ограничена limit чтения; limit экспорта может только дополнительно уменьшить число строк. Без limit выгружается вся сохранённая таблица, не страница pageSize. Сохраняет неполные выборки с предупреждением.',
                $obj(['table_ids'=>$lst($s,20,1),'limit'=>$i(100000,1)],['table_ids'])],
        ];
        $list+=McpReadTools::definitions();
        if ($this->verified!==null) $list+=McpUppVerified::definitions();
        $out=[];
        foreach ($list as $name=>[$description,$parameters]) {
            if ($parameters['properties']===[]) $parameters['properties']=new \stdClass();
            $out[$name]=['type'=>'function','function'=>['name'=>$name,'description'=>$description,'parameters'=>$parameters]];
        }
        return $out;
    }
    private static function json(mixed $v):string {return json_encode($v,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);}
    private static function isReferenceType(string $type):bool
    {
        return preg_match('/^(Catalog|Document|ChartOfAccounts|ChartOfCharacteristicTypes)_[\pL\pN_]{1,110}$/uD',$type)===1;
    }
    private function ref(string $guid,?string $type=null):?string
    {
        $guid=strtolower($guid);
        if ($guid==='00000000-0000-0000-0000-000000000000') return null;
        if (!isset($this->ids[$guid])) { $id='ref_'.bin2hex(random_bytes(6));$this->ids[$guid]=$id;$this->refs[$id]=$guid; }
        $token=$this->ids[$guid];
        if ($type!==null&&self::isReferenceType($type)) {
            if (!array_key_exists($token,$this->refTypes)) $this->refTypes[$token]=$type;
            elseif ($this->refTypes[$token]!==$type) $this->refTypes[$token]=false;
        }
        return $token;
    }
    private function rememberRowReferences(array $row,?string $source):void
    {
        // Type from the actual source or actual returned companion _Type, never the question or an assumed field name.
        $source=$row['entitySet']??$source;
        if (is_string($source)&&self::isReferenceType($source)&&Report::isGuid($row['Ref_Key']??null)) $this->ref($row['Ref_Key'],$source);
        foreach ($row as $k=>$v) {
            if (!is_string($k)||!Report::isGuid($v)||!is_string($row[$k.'_Type']??null)) continue;
            $type=preg_replace('/^StandardODATA\./','',$row[$k.'_Type']);
            if (is_string($type)&&self::isReferenceType($type)) $this->ref($v,$type);
        }
    }

    private function resolve(string $ref):string
    {
        if (!isset($this->refs[$ref])) throw new \InvalidArgumentException('Ссылка отсутствует в контексте этого чата: найдите объект инструментом чтения.');
        return $this->refs[$ref];
    }
    private function publicValue(mixed $v):mixed
    {
        if (Report::isGuid($v)) return $this->ref($v);
        if (is_string($v)) return mb_substr(Report::publicText($v),0,1000);
        if (is_array($v)) { $result=[];foreach ($v as $k=>$value) {
            if (is_string($k)&&(PublishedSchema::sensitive($k)||str_ends_with($k,'_Base64Data'))) continue;
            $result[$k]=$this->publicValue($value);
        }return $result; }
        return $v;
    }
    private function parameters(array $a):array
    {
        if (isset($a['organization'])) $a['organization']=str_starts_with($a['organization'],'ref_')?$this->resolve($a['organization']):$this->reader->resolveOrganization($a['organization']);
        foreach (['counterpartyRef','responsibleRef','contractRef','ref'] as $k) if (isset($a[$k])) $a[$k]=$this->resolve($a[$k]);
        foreach (['refs','warehouses'] as $k) if (isset($a[$k])) $a[$k]=array_map(fn($v)=>$this->resolve($v),$a[$k]);
        if (isset($a['group'])&&str_starts_with($a['group'],'ref_')) $a['group']=$this->resolve($a['group']);
        if (isset($a['groups'])) $a['groups']=array_map(fn($v)=>str_starts_with($v,'ref_')?$this->resolve($v):$v,$a['groups']);
        foreach ($a['filters']??[] as $i=>$f) if (is_string($f['value'])&&str_starts_with($f['value'],'ref_')) {
            $token=$f['value'];$a['filters'][$i]['value']=$this->resolve($token);
            $type=$this->refTypes[$token]??null;
            if (is_string($type)) {
                if (isset($f['type'])&&$f['type']!==$type) throw new \InvalidArgumentException('Тип ссылки не совпадает с источником '.$type.'.');
                $a['filters'][$i]['type']=$type;
            }
        }
        return $a;
    }
    /** Upstream pageOf/fitToChars/snapshotFields. Offset refers to local result rows, never server register $skip. */
    private function page(array $rows,array $a,array $head,bool $capped=false,int $maxBytes=self::PAGE_BYTES):array
    {
        $snapshot=substr(hash('sha256',self::json(['head'=>$head,'rows'=>$rows])),0,16);
        $offset=$a['offset']??0;$limit=$a['limit']??100;
        $changed=isset($a['snapshot'])&&$a['snapshot']!==$snapshot;
        if ($capped&&$offset>0) throw new \InvalidArgumentException('Выборка превысила лимит. Продолжения нет; сузьте отбор.');
        $items=[];$used=strlen(self::json($head))+500;
        $candidates=array_slice($rows,$offset,$limit);
        if (!empty($a['compact'])) $candidates=$this->reader->compact($candidates);
        foreach ($candidates as $row) {
            if (is_array($row)) $this->rememberRowReferences($row,$head['source']??null);
            $shown=$this->publicValue($row);$used+=strlen(self::json($shown))+1;
            if ($used>$maxBytes) break;
            $items[]=$shown;
        }
        $next=$offset+count($items);
        $more=$next<count($rows);
        $ret=['offset'=>$offset,'returned'=>count($items),'truncated'=>$more||$capped,'snapshot'=>$snapshot,'items'=>$items,'completeSelection'=>!$capped];
        if ($changed) { $ret['dataChanged']=true;$ret['note']='Данные изменились; прочитайте заново с offset=0.'; }
        elseif (!$capped&&$more&&count($items)>0) $ret['nextOffset']=$next;
        elseif ($capped) $ret['note']='Прочитана только часть выборки; сузьте отбор. Продолжения нет.';
        elseif ($more) $ret['note']='Строка не помещается; сузьте select.';
        return $ret;
    }
    private function table(array $found,array $a,string $note,array $summary=[]):array
    {
        $e=$found['entity'];$rows=$found['rows'];$matched=count($rows);
        if (isset($a['limit'])) $rows=array_slice($rows,0,$a['limit']);
        // Report the actual scope passed to the tool, not a reconstruction of user intent.
        $scope=array_diff_key($a,array_flip(['limit','pageSize','offset','snapshot','select','compact']));
        if (isset($scope['organization'])&&Report::isGuid($scope['organization'])) $this->ref($scope['organization'],'Catalog_Организации');
        $head=['source'=>$e['entitySet'],'matched'=>$matched,'selected'=>count($rows),'selectionLimit'=>$a['limit']??null,
            'appliedScope'=>$this->publicValue($scope)];
        if ($summary!==[]&&count($rows)<$matched) $head['summaryScope']='all_matched_rows';
        $pageArgs=$a;$pageArgs['limit']=min(50,$a['pageSize']??30);
        $page=$this->page($rows,$pageArgs,$head,$found['capped'],4000);
        $id='table_'.(count($this->tables)+1);
        $numbers=[];
        foreach ($found['select'] as $f) if (preg_match('/^Edm\.(Decimal|Double|Single|Int64|Int32|Int16|Byte|SByte)$/D',$e['properties'][$f]['type']??'')) $numbers[]=$f;
        $period=($a['function']??null)==='Balance'&&isset($a['to'])?['as_of_start_of_day'=>$a['to']]:(isset($a['from'],$a['to'])?['start'=>$a['from'],'end_inclusive'=>$a['to']]:null);
        $this->tables[$id]=['source'=>$e['entitySet'],'rows'=>$rows,'row_count'=>count($rows),'partial'=>$found['capped'],
            'number_fields'=>$numbers,'period'=>$period,'filters'=>[],'currency'=>null,'methodology_note'=>$note,'compact'=>!empty($a['compact'])];
        return ['status'=>'ok','table_id'=>$id]+$head+['summary'=>$this->publicValue($summary),'rows'=>$page['items'],'note'=>trim(($page['note']??'').' '.$note)]+array_diff_key($page,array_flip(['items','note']));
    }
    private function organizations():array
    {
        $rows=$this->reader->organizations();
        foreach ($rows as $row) if (Report::isGuid($row['ref']??null)) $this->ref($row['ref'],'Catalog_Организации');
        return ['status'=>'ok','organizations'=>$this->publicValue($rows)];
    }
    private function listEntities(array $a):array
    {
        $m=$this->reader->metadata();$matched=[];$counts=[];
        foreach ($m['entities'] as $e) {
            if (isset($a['class'])&&$a['class']!==$e['class']) continue;
            if (isset($a['search'])&&!str_contains(mb_strtolower($e['entitySet']),mb_strtolower($a['search']))) continue;
            $counts[$e['class']]=($counts[$e['class']]??0)+1;
            $matched[$e['class']][]=['entitySet'=>$e['entitySet'],'name'=>$e['shortName'],'class'=>$e['class']];
        }
        $all=array_merge([], ...array_values($matched));
        $head=['odataVersion'=>$m['odataVersion'],'total'=>count($all),'countsByClass'=>$counts];
        $page=$this->page($all,$a,$head);return ['status'=>'ok']+$head+$page;
    }
    private function describe(array $a):array
    {
        $e=$this->reader->entity($a['entitySet']);$virtual=$this->reader->virtualDefinitions($e['entitySet']);
        if (isset($a['function'])) {
            $v=$virtual[$a['function']]??null;
            if ($v===null) throw new \InvalidArgumentException('Функция не опубликована.');
            $fields=array_values(array_filter($v['fields'],[McpQuery::class,'readable']));
            $head=['entitySet'=>$e['entitySet'],'function'=>$a['function'],'dimensions'=>$v['dimensions'],
                'filterFields'=>array_keys(array_filter($v['filters'],[McpQuery::class,'readable'])),'fieldCount'=>count($fields)];
        } else {
            $fields=array_values(array_filter($e['properties'],static fn($p)=>!PublishedSchema::sensitive($p['name'])&&!str_ends_with($p['name'],'_Base64Data')));
            $head=['entitySet'=>$e['entitySet'],'class'=>$e['class'],'keys'=>$e['keys'],'fieldCount'=>count($fields),'virtualFunctions'=>array_keys($virtual),'relations'=>array_slice(array_values($e['navigations']),0,20),'relationCount'=>count($e['navigations'])];
        }
        $page=$this->page($fields,$a,$head);return ['status'=>'ok']+$head+['fields'=>$page['items']]+array_diff_key($page,['items'=>true]);
    }
    private function searchDocumentRows(array $a):array
    {
        $e=$this->reader->entity($a['entitySet']);
        if ($e['class']!=='document'||!isset($e['properties']['Ref_Key'],$e['properties']['Date'],$e['properties']['Number'])) throw new \InvalidArgumentException('Укажите опубликованный тип документа.');
        $fields=array_values(array_intersect(['Ref_Key','Number','Date','Posted','DeletionMark','СуммаДокумента','ВалютаДокумента_Key','Контрагент_Key','Контрагент','Контрагент_Type','Организация_Key','НомерВходящегоДокумента','Ответственный_Key','Менеджер_Key'],array_keys($e['properties'])));
        $filters=[];$extra=[];$number=null;
        foreach (['from'=>'ge','to'=>'le'] as $k=>$op) if (isset($a[$k])) $filters[]=['field'=>'Date','op'=>$op,'value'=>$a[$k]];
        if (isset($a['organization'])) $filters[]=['field'=>'Организация_Key','op'=>'eq','value'=>$a['organization']];
        if (isset($a['counterpartyRef'])) $filters[]=isset($e['properties']['Контрагент_Key'])?
            ['field'=>'Контрагент_Key','op'=>'eq','value'=>$a['counterpartyRef']]:['field'=>'Контрагент','op'=>'eq','value'=>$a['counterpartyRef'],'type'=>'Catalog_Контрагенты'];
        if (isset($a['responsibleRef'])) $filters[]=['field'=>isset($e['properties']['Ответственный_Key'])?'Ответственный_Key':'Менеджер_Key','op'=>'eq','value'=>$a['responsibleRef']];
        if (!empty($a['postedOnly'])) $filters[]=['field'=>'Posted','op'=>'eq','value'=>true];
        foreach (['minAmount'=>'ge','maxAmount'=>'le'] as $k=>$op) if (isset($a[$k])) $filters[]=['field'=>'СуммаДокумента','op'=>$op,'value'=>$a[$k]];
        foreach (['purposeContains'=>'НазначениеПлатежа','commentContains'=>'Комментарий'] as $k=>$f) if (isset($a[$k])) $filters[]=['field'=>$f,'op'=>'contains','value'=>$a[$k]];
        if (isset($a['operationKind'])) $filters[]=['field'=>isset($e['properties']['ВидОперации'])?'ВидОперации':'ХозяйственнаяОперация','op'=>'eq','value'=>$a['operationKind']];
        // Port doc-number.ts: coarse server filter, exact own/incoming number comparison on local rows.
        if (isset($a['number'])) {
            $needle=trim(preg_replace('/^(№|#)\s*/u','',trim($a['number']))??'');
            $normalized=mb_strtolower(preg_replace('/\s+/u','',$needle)??'');
            if ($normalized==='') throw new \InvalidArgumentException('Пустой номер.');
            $digits=ctype_digit($normalized)?preg_replace('/^0+(?=\d)/','',$normalized):null;
            $number=[$normalized,$digits];
            $parts=[$digits!==null?'endswith(Number, '.McpQuery::string($digits).')':McpQuery::contains('Number',$needle)];
            if (isset($e['properties']['НомерВходящегоДокумента'])) $parts[]=McpQuery::contains('НомерВходящегоДокумента',$digits??$needle);
            $extra[]='('.implode(' or ',$parts).')';
        }
        $found=$this->reader->readRows($e,['select'=>$fields,'filters'=>$filters,'orderBy'=>'Date','descending'=>true],$extra);
        if ($number!==null) {
            [$normalized,$digits]=$number;
            $norm=static fn($v)=>mb_strtolower(preg_replace('/\s+/u','',(string)$v)??'');
            $zero=static fn($v)=>preg_replace('/^0+(?=\d)/','',$v);
            $found['rows']=array_values(array_filter($found['rows'],static function($r)use($normalized,$digits,$norm,$zero) {
                $own=$norm($r['Number']);$incoming=$norm($r['НомерВходящегоДокумента']??'');
                return $own===$normalized||$incoming===$normalized||($digits!==null&&
                    ((preg_match('/(\d+)$/D',$own,$m)&&$zero($m[1])===$digits)||(ctype_digit($incoming)&&$zero($incoming)===$digits)));
            }));
        }
        return $found;
    }
    private function searchDocuments(array $a):array
    {
        if (isset($a['entitySet'])) return $this->table($this->searchDocumentRows($a),$a,'Реестр документов, не итог оборота регистра.');
        $kinds=[
            'sales'=>['Document_РеализацияТоваровУслуг','Document_РеализацияТоваровИУслуг'],
            'purchases'=>['Document_ПоступлениеТоваровУслуг','Document_ПоступлениеТоваровИУслуг'],
            'customer_invoices'=>['Document_СчетНаОплатуПокупателю','Document_СчетПокупателю'],
            'bank'=>['Document_ПлатежноеПоручениеВходящее','Document_ПлатежноеПоручениеИсходящее','Document_ПоступлениеНаРасчетныйСчет','Document_СписаниеСРасчетногоСчета'],
            'cash'=>['Document_ПриходныйКассовыйОрдер','Document_РасходныйКассовыйОрдер'],
            'vat_invoices'=>['Document_СчетФактураВыданный','Document_СчетФактураПолученный'],
            'warehouse'=>['Document_ПеремещениеТоваров','Document_ОприходованиеТоваров','Document_СписаниеТоваров','Document_ИнвентаризацияТоваровНаСкладе'],
            'prices'=>['Document_УстановкаЦенНоменклатуры'],
            'orders'=>['Document_ЗаказПокупателя','Document_ЗаказПоставщику'],
            'payment_requests'=>['Document_ЗаявкаНаРасходованиеДенежныхСредств'],
        ];
        $sets=isset($a['kind'])?$kinds[$a['kind']]:array_merge(...array_values($kinds));
        $sets=array_values(array_intersect($sets,array_keys($this->reader->metadata()['entities'])));
        if (!$sets) throw new \InvalidArgumentException('Типы документов не опубликованы; можно выбрать entitySet из метаданных.');
        $rows=[];$properties=['entitySet'=>['type'=>'Edm.String']];$partial=false;$failures=[];
        foreach ($sets as $set) {
            try {
                $part=$this->searchDocumentRows(['entitySet'=>$set]+$a);
                foreach ($part['rows'] as $r) $rows[]=['entitySet'=>$set]+$r;
                $properties+=$part['entity']['properties'];$partial=$partial||$part['capped'];
            } catch (\InvalidArgumentException|UpstreamError $e) { $failures[]=['entitySet'=>$set,'message'=>$e->getMessage()];$partial=true; }
        }
        usort($rows,static fn($x,$y)=>strcmp($y['Date'],$x['Date'])?:strcmp($x['Ref_Key'],$y['Ref_Key']));
        return $this->table(['rows'=>$rows,'capped'=>$partial,'select'=>array_keys($properties),'entity'=>['entitySet'=>'documents','properties'=>$properties]],$a,
            'Реестр документов нескольких опубликованных видов; не финансовый итог.',['unavailable'=>$failures]);
    }
    private function document(array $a):array
    {
        $e=$this->reader->entity($a['entitySet']);
        if ($e['class']!=='document'||!isset($e['properties']['Ref_Key'])) throw new \InvalidArgumentException('Укажите опубликованный документ.');
        $obj=$this->reader->get($e['entitySet'],[],$a['ref']);$row=$obj['d']??$obj;
        if (!is_array($row)||strcasecmp((string)($row['Ref_Key']??''),$a['ref'])!==0) throw new UpstreamError('response','1С');
        $head=[];$tables=[];
        foreach ($e['properties'] as $f=>$p) {
            if (str_starts_with($p['type'],'Collection(')&&is_array($row[$f]??null)&&array_is_list($row[$f])) {
                $tables[$f]=$row[$f];
            } elseif (McpQuery::readable($p)&&array_key_exists($f,$row)&&($row[$f]===null||is_scalar($row[$f]))) $head[$f]=$row[$f];
        }
        if (isset($a['table'])) {
            $name=$a['table'];if (!isset($tables[$name])) throw new \InvalidArgumentException('Табличная часть отсутствует.');
            $rows=[];
            foreach ($tables[$name] as $r) {
                if (!is_array($r)) throw new UpstreamError('response','1С');
                $clean=[];foreach ($r as $k=>$v) if (is_string($k)&&!PublishedSchema::sensitive($k)&&!str_ends_with($k,'_Base64Data')&&($v===null||is_scalar($v))) $clean[$k]=$v;
                $rows[]=$clean;
            }
            usort($rows,static fn($x,$y)=>(int)($x['LineNumber']??0)<=>(int)($y['LineNumber']??0));
            $type=preg_replace('/^Collection\([^.]++\.([^()]+)\)$/D','$1',$e['properties'][$name]['type']);
            $props=$this->reader->metadata()['types'][$type]['properties']??[];
            $select=array_values(array_unique(array_merge([], ...array_map('array_keys',$rows))));
            return $this->table(['rows'=>$rows,'capped'=>false,'limit'=>count($rows),'select'=>$select,
                'entity'=>['entitySet'=>$e['entitySet'].'/'.$name,'properties'=>$props]],$a,'Табличная часть документа.');
        }
        if (!empty($a['compact'])) $head=$this->reader->compact([$head])[0];
        $fields=array_map(static fn($f,$v)=>['field'=>$f,'value'=>$v],array_keys($head),array_values($head));
        if (isset($a['limit'])) $fields=array_slice($fields,0,$a['limit']);
        $pageArgs=$a;$pageArgs['limit']=min(50,$a['pageSize']??30);
        $page=$this->page($fields,$pageArgs,['entitySet'=>$e['entitySet']],false,4000);
        return ['status'=>'ok','entitySet'=>$e['entitySet'],'fields'=>$page['items'],'tableNames'=>array_map('count',$tables),'note'=>'Табличные части: прочитайте по table. Для отдельных полей используйте поиск.']+array_diff_key($page,['items'=>true]);
    }
    private function verified(string $name,array $a,callable $guard):array
    {
        if ($this->verified===null) return ['status'=>'method_unavailable'];
        // Explicit old report formulas only; never run the old planner or intent rules.
        if (str_starts_with($a['organization'],'ref_')) {
            $ref=$this->resolve($a['organization']);
            $names=array_column($this->reader->organizations(),'name','ref');
            $a['organization']=$names[$ref]??throw new \InvalidArgumentException('Организация не найдена.');
        }
        if (isset($a['project'])&&str_starts_with($a['project'],'ref_')) {
            $ref=$this->resolve($a['project']);
            $set='Catalog_Проекты';
            $r=$this->reader->readCatalog(['catalog'=>$set,'select'=>['Ref_Key','Description'],'filters'=>[['field'=>'Ref_Key','op'=>'eq','value'=>$ref]]]);
            if (count($r['rows'])!==1) throw new \InvalidArgumentException('Проект не найден.');
            $a['project']=$r['rows'][0]['Description'];
        }
        $r=$this->verified->execute($name,$a,$guard);
        $ids=[];$attachment=$r['attachment'];
        if ($attachment!==null) {
            foreach ($attachment['tables']??[] as $table) {
                $id='table_'.(count($this->tables)+1);$this->tables[$id]=$table;$ids[]=$id;
            }
            if ($r['excel']) $this->attachment=$attachment;
        }
        return ['status'=>$r['status'],'report'=>mb_substr($r['report'],0,4000),'table_ids'=>$ids,'excel_ready'=>$r['excel']&&$attachment!==null];
    }
    private function export(array $a):array
    {
        $tables=[];
        foreach ($a['table_ids'] as $id) { if (!isset($this->tables[$id])) throw new \InvalidArgumentException('Неизвестная локальная таблица.');$table=$this->tables[$id];if (isset($a['limit'])) { $table['rows']=array_slice($table['rows'],0,$a['limit']);$table['row_count']=count($table['rows']);unset($table['total_row']); }if (!empty($table['compact'])) $table['rows']=$this->reader->compact($table['rows']);$tables[]=$table; }
        $this->attachment=['kind'=>'report','title'=>'Данные 1С','organization'=>'См. отбор запроса','tables'=>$tables,'comparison'=>null,'warnings'=>[]];
        return ['status'=>'ok','excel_ready'=>true,'exportedRows'=>array_column($tables,'row_count')];
    }
    public function execute(string $name,array $a,\DateTimeImmutable $today,callable $guard):array
    {
        try {
            $guard();
            if (isset(McpReadTools::definitions()[$name])) {
                $a=$this->parameters($a);$r=$this->readTools->execute($name,$a,$today);
                return isset($r['found'])?$this->table($r['found'],$a,$r['note'],$r['summary']):$r;
            }
            if (isset(McpUppVerified::definitions()[$name])) return $this->verified($name,$a,$guard);
            if (in_array($name,['read_schema_read_catalog','read_schema_read_register','read_document_search_documents','read_document_get_document','upp_read_virtual'],true)) $a=$this->parameters($a);
            return match($name) {
                'read_system_list_organizations'=>$this->organizations(),
                'read_schema_list_entities'=>$this->listEntities($a),
                'read_schema_describe_entity'=>$this->describe($a),
                'read_schema_read_catalog'=>$this->table($this->reader->readCatalog($a),$a,'Элементы справочника.'),
                'read_schema_read_register'=>$this->table($this->reader->readRegister($a),$a,'Строки регистра, не итоги. Движения могут включать сторно.'),
                'read_document_search_documents'=>$this->searchDocuments($a),
                'read_document_get_document'=>$this->document($a),
                'upp_read_virtual'=>$this->table($this->reader->readVirtual($a),$a,'Прямые данные виртуальной таблицы; не штатный сверенный отчёт.'),
                'export_excel'=>$this->export($a),
                default=>['status'=>'unknown_tool'],
            };
        } catch (McpSelectionOverflow $e) {return ['status'=>'selection_overflow','message'=>Report::publicText($e->getMessage())];}
        catch (\InvalidArgumentException $e) {return ['status'=>'invalid_arguments','message'=>Report::publicText($e->getMessage())];}
        catch (UpstreamError $e) {return ['status'=>$e->reason,'message'=>$e->getMessage()];}
    }
}

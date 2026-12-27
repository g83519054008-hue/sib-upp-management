<?php
declare(strict_types=1);
namespace Sib\Management;

/** EDMX-driven discovery, following the design of evilbruce666/1c-odata-mcp.
 * No object-specific business rules. Only published scalar rows and known read-only virtual functions.
 */
final class PublishedSchema
{
    private array $entries=[];
    public function __construct(string $xml)
    {
        if (strlen($xml)>20*1024*1024 || preg_match('/<!\s*(?:DOCTYPE|ENTITY)/i',$xml)) {
            throw new UpstreamError('response','1С');
        }
        $doc=new \DOMDocument();
        if (!@$doc->loadXML($xml,LIBXML_NONET|LIBXML_COMPACT)) { throw new UpstreamError('response','1С'); }
        $xp=new \DOMXPath($doc);
        $types=[]; $associations=[]; $sets=[]; $functions=[];
        foreach ($xp->query('//*[local-name()="Schema"]') as $schema) {
            $ns=$schema->getAttribute('Namespace');
            foreach ($schema->childNodes as $node) {
                if (!$node instanceof \DOMElement) { continue; }
                $name=$node->getAttribute('Name');
                if ($node->localName==='Association') {
                    foreach ($node->childNodes as $end) {
                        if ($end instanceof \DOMElement && $end->localName==='End' && $end->getAttribute('Multiplicity')!=='*') {
                            $associations[$ns.'.'.$name][$end->getAttribute('Role')]=$end->getAttribute('Type');
                        }
                    }
                }
                if (in_array($node->localName,['EntityType','ComplexType'],true)) {
                    $fields=[]; $native=[]; $keys=[]; $nav=[];
                    foreach ($node->childNodes as $p) {
                        if (!$p instanceof \DOMElement) { continue; }
                        $f=$p->getAttribute('Name');
                        if ($p->localName==='Key') {
                            foreach ($p->childNodes as $k) {
                                if ($k instanceof \DOMElement && $k->localName==='PropertyRef') { $keys[]=$k->getAttribute('Name'); }
                            }
                        } elseif ($p->localName==='Property' && self::safeName($f)) {
                            $type=$p->getAttribute('Type');
                            $kind=self::scalarType($type);
                            if ($kind!==null && !self::sensitive($f)) { $fields[$f]=$kind; $native[$f]=$type; }
                        } elseif ($p->localName==='NavigationProperty') {
                            $nav[$f]=[$p->getAttribute('Relationship'),$p->getAttribute('ToRole')];
                        }
                    }
                    $types[$ns.'.'.$name]=['fields'=>$fields,'metadata_types'=>$native,'keys'=>$keys,'nav'=>$nav];
                }
                if ($node->localName==='EntityContainer') {
                    foreach ($node->childNodes as $item) {
                        if (!$item instanceof \DOMElement) { continue; }
                        if ($item->localName==='EntitySet' && self::safeName($item->getAttribute('Name'))) {
                            $sets[$item->getAttribute('Name')]=$item->getAttribute('EntityType');
                        }
                        if ($item->localName==='FunctionImport' && $item->getAttribute('IsBindable')==='true'
                            && $item->getAttribute('IsSideEffecting')==='false'
                            && in_array($item->getAttribute('Name'),['Balance','Turnovers','BalanceAndTurnovers'],true)) {
                            $params=[];
                            foreach ($item->childNodes as $param) {
                                if ($param instanceof \DOMElement && $param->localName==='Parameter') {
                                    $params[$param->getAttribute('Name')]=$param->getAttribute('Type');
                                }
                            }
                            if (preg_match('/^Collection\(([^()]+)\)$/D',$item->getAttribute('ReturnType'),$m)) {
                                $functions[]=[$item->getAttribute('Name'),$params,$m[1]];
                            }
                        }
                    }
                }
            }
        }
        $byType=array_flip($sets);
        foreach ($sets as $entity=>$type) {
            $t=$types[$type]??null;
            if ($t===null || $t['fields']===[]) { continue; }
            // RecordSet wrappers are NOT flat register rows. Prefer the actual RecordType EntitySet.
            if (preg_match('/^(Accumulation|Information|Accounting|Calculation)Register_/D',$entity)
                && !str_ends_with($entity,'_RecordType')) { continue; }
            $relations=[];
            foreach ($t['nav'] as $name=>[$relationship,$role]) {
                $target=$byType[$associations[$relationship][$role]??'']??null;
                if ($target!==null && ($t['fields'][$name.'_Key']??null)==='guid') { $relations[$name.'_Key']=$target; }
            }
            $this->entries[$entity]=['alias'=>$entity,'entity'=>$entity,'kind'=>'published_rows','description'=>$entity,
                'fields'=>$t['fields'],'metadata_types'=>$t['metadata_types'],'filter_fields'=>$t['fields'],
                'keys'=>$t['keys'],'relations'=>$relations,'function'=>null];
        }
        foreach ($functions as [$fn,$params,$return]) {
            $entity=$byType[$params['bindingParameter']??'']??null;
            if ($entity===null || !isset($types[$return])) { continue; }
            $accounting=str_starts_with($entity,'AccountingRegister_');
            if (!$accounting && !str_starts_with($entity,'AccumulationRegister_')) { continue; }
            $filter=$types[($sets[$entity.'_RecordType']??'')]['fields']??[];
            $result=$types[$return];
            // Only the argument forms already proven on UPP, never invoke arbitrary functions.
            $expected=$fn==='Balance'?['Period']:['StartPeriod','EndPeriod'];
            $expectedTypes=['bindingParameter'=>$sets[$entity],'Condition'=>'Edm.String','Dimensions'=>'Edm.String'];
            foreach ($expected as $name) { $expectedTypes[$name]='Edm.DateTime'; }
            if ($accounting) {
                $expectedTypes+=['AccountCondition'=>'Edm.String','ExtraDimensions'=>'Edm.String'];
                if ($fn==='Turnovers') { $expectedTypes+=['BalancedAccountCondition'=>'Edm.String','BalancedExtraDimensions'=>'Edm.String']; }
                // The account predicate belongs to AccountCondition, not the record Condition.
                if (($result['fields']['Account_Key']??null)!=='guid') { continue; }
                $filter['Account_Key']='guid';
            }
            if (array_diff_assoc($expectedTypes,$params)!==[] || array_diff_assoc($params,$expectedTypes)!==[]) { continue; }
            $dims=[];
            foreach (array_intersect_key($result['fields'],$filter) as $field=>$kind) {
                if (str_ends_with($field,'_Type') || ($accounting && $field==='Account_Key') || in_array($field,['Recorder','LineNumber','Period'],true)) { continue; }
                $dims[]=preg_replace('/_Key$/D','',$field);
            }
            $alias=$entity.'/'.$fn;
            $relations=$this->entries[$entity.'_RecordType']['relations']??[];
            if ($accounting && isset($relations['AccountDr_Key'],$relations['AccountCr_Key']) &&
                $relations['AccountDr_Key']===$relations['AccountCr_Key']) {
                $relations['Account_Key']=$relations['AccountDr_Key'];
            }
            $this->entries[$alias]=['alias'=>$alias,'entity'=>$entity,'kind'=>'published_virtual','description'=>$alias,
                'function'=>$fn,'fields'=>$result['fields'],'metadata_types'=>$result['metadata_types'],
                'filter_fields'=>$filter,'dimensions'=>array_values(array_unique($dims)),
                'account_condition'=>$accounting,
                'relations'=>$relations,'keys'=>[]];
        }
        if ($this->entries===[]) { throw new UpstreamError('response','1С'); }
        ksort($this->entries,SORT_STRING);
    }
    public static function safeName(string $name):bool
    { return preg_match('/^[\pL_][\pL\pN_]{0,127}$/uD',$name)===1; }
    public static function sensitive(string $field):bool
    {
        return preg_match('/password|passwd|secret|token|apikey|privatekey|парол|секрет|токен|ключдоступа|^ИНН$|^КПП$|номерсч[её]та|паспорт|снилс|телефон|email|электроннаяпочта/iu',$field)===1;
    }
    private static function scalarType(string $type):?string
    {
        return match($type) {
            'Edm.String'=>'string','Edm.Guid'=>'guid','Edm.Boolean'=>'bool','Edm.DateTime'=>'date',
            'Edm.Decimal','Edm.Double','Edm.Single','Edm.Int16','Edm.Int32','Edm.Int64','Edm.Byte','Edm.SByte'=>'number',
            default=>null,
        };
    }
    public function describe(string $alias):?array { return $this->entries[$alias]??null; }
    public function search(string $query,int $limit,int $skip):array
    {
        $words=preg_split('/[^\pL\pN]+/u',mb_strtolower($query),-1,PREG_SPLIT_NO_EMPTY)?:[];
        $matches=[];
        foreach ($this->entries as $alias=>$entry) {
            $name=mb_strtolower(preg_replace('/(?<=[а-яёa-z0-9])(?=[А-ЯЁA-Z])/u',' ',$alias)??$alias);
            $ok=true;
            foreach ($words as $word) { if (!str_contains($name,$word)) { $ok=false; break; } }
            if ($ok) { $matches[]=array_intersect_key($entry,array_flip(['alias','kind','description','function'])); }
        }
        return ['sources'=>array_slice($matches,$skip,$limit),'count'=>count($matches),'has_more'=>$skip+$limit<count($matches)];
    }
}

<?php
declare(strict_types=1);
namespace Sib\Management;

/** PHP port: 1c-odata-mcp src/odata/metadata.ts, MIT, a97df1be982231a81ec57582aa33b9a6feb229b4. */
final class McpMetadata
{
    private const PREFIX=['Catalog_'=>'catalog','Document_'=>'document','DocumentJournal_'=>'documentJournal',
        'AccumulationRegister_'=>'accumulationRegister','AccountingRegister_'=>'accountingRegister',
        'InformationRegister_'=>'informationRegister','CalculationRegister_'=>'calculationRegister','Enum_'=>'enum',
        'ChartOfAccounts_'=>'chartOfAccounts','ChartOfCharacteristicTypes_'=>'chartOfCharacteristicTypes','Constant_'=>'constant',
        'BusinessProcess_'=>'businessProcess','Task_'=>'task','ExchangePlan_'=>'exchangePlan'];
    public static function classify(string $name):array
    {
        foreach (self::PREFIX as $p=>$c) { if (str_starts_with($name,$p)) return ['class'=>$c,'shortName'=>substr($name,strlen($p))]; }
        return ['class'=>'other','shortName'=>$name];
    }
    private static function strip(string $name):string { return substr($name,(strrpos($name,'.')===false?-1:strrpos($name,'.'))+1); }
    public static function parse(string $xml):array
    {
        if (strlen($xml)>20*1024*1024 || preg_match('/<!\s*(?:DOCTYPE|ENTITY)/i',$xml)) throw new UpstreamError('response','1С');
        $doc=new \DOMDocument();
        if (!@$doc->loadXML($xml,LIBXML_NONET|LIBXML_COMPACT)) throw new UpstreamError('response','1С');
        $xp=new \DOMXPath($doc);
        $schema=$xp->query('//*[local-name()="DataServices"]/*[local-name()="Schema"]')->item(0);
        if (!$schema instanceof \DOMElement) throw new UpstreamError('response','1С');
        $version='3.0';
        foreach ($schema->parentNode->attributes as $a) if ($a->localName==='DataServiceVersion') $version=$a->value;
        $types=[]; $assoc=[]; $sets=[]; $functions=[];
        foreach ($schema->childNodes as $node) {
            if (!$node instanceof \DOMElement) continue;
            $name=$node->getAttribute('Name');
            if ($node->localName==='EntityType' || $node->localName==='ComplexType') {
                $properties=[]; $keys=[]; $nav=[];
                foreach ($node->childNodes as $p) {
                    if (!$p instanceof \DOMElement) continue;
                    $n=$p->getAttribute('Name');
                    if ($p->localName==='Property') $properties[$n]=['name'=>$n,'type'=>$p->getAttribute('Type'),'nullable'=>$p->getAttribute('Nullable')!=='false'];
                    elseif ($p->localName==='Key') foreach ($p->childNodes as $k) {
                        if ($k instanceof \DOMElement && $k->localName==='PropertyRef') $keys[]=$k->getAttribute('Name');
                    }
                    elseif ($p->localName==='NavigationProperty') $nav[$n]=[self::strip($p->getAttribute('Relationship')),$p->getAttribute('ToRole')];
                }
                $types[$name]=['properties'=>$properties,'keys'=>$keys,'nav'=>$nav];
            } elseif ($node->localName==='Association') {
                foreach ($node->childNodes as $p) if ($p instanceof \DOMElement && $p->localName==='End')
                    $assoc[$name][$p->getAttribute('Role')]=['toType'=>self::strip($p->getAttribute('Type')),'collection'=>$p->getAttribute('Multiplicity')==='*'];
            } elseif ($node->localName==='EntityContainer') {
                foreach ($node->childNodes as $p) {
                    if (!$p instanceof \DOMElement) continue;
                    if ($p->localName==='EntitySet') $sets[$p->getAttribute('Name')]=self::strip($p->getAttribute('EntityType'));
                    // UPP extension: expose only the existing read-only virtual-function signatures.
                    if ($p->localName==='FunctionImport' && $p->getAttribute('IsBindable')==='true' && $p->getAttribute('IsSideEffecting')==='false'
                        && in_array($p->getAttribute('Name'),['Balance','Turnovers','BalanceAndTurnovers'],true)) {
                        $params=[];
                        foreach ($p->childNodes as $a) if ($a instanceof \DOMElement && $a->localName==='Parameter') $params[$a->getAttribute('Name')]=$a->getAttribute('Type');
                        $functions[]=[$p->getAttribute('Name'),$params,$p->getAttribute('ReturnType')];
                    }
                }
            }
        }
        $entities=[];
        foreach ($sets as $name=>$type) {
            $raw=$types[$type]??['properties'=>[],'keys'=>[],'nav'=>[]];
            $nav=[];
            foreach ($raw['nav'] as $n=>[$rel,$role]) $nav[$n]=['name'=>$n]+($assoc[$rel][$role]??['toType'=>'','collection'=>false]);
            $entities[$name]=['entitySet'=>$name,'entityType'=>$type]+self::classify($name)+
                ['keys'=>$raw['keys'],'properties'=>$raw['properties'],'navigations'=>$nav];
        }
        if ($entities===[]) throw new UpstreamError('response','1С');
        return ['odataVersion'=>$version,'entities'=>$entities,'types'=>$types,'functions'=>$functions];
    }
}

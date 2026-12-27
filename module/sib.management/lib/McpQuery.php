<?php
declare(strict_types=1);
namespace Sib\Management;

/** PHP port: 1c-odata-mcp src/odata/query.ts and typed condition() in src/odata/register-rows.ts (MIT). */
final class McpQuery
{
    public const OPS=['eq','ne','gt','ge','lt','le','contains'];
    public static function identifier(string $s):string
    {
        if (!preg_match('/^[\pL_][\pL\pN_]{0,127}$/uD',$s)) throw new \InvalidArgumentException('Некорректное имя поля или объекта.');
        return $s;
    }
    public static function string(string $s):string { return "'".str_replace("'","''",$s)."'"; }
    public static function guid(string $s):string
    {
        $s=strtolower(trim(str_replace(['{','}'],'',$s)));
        if (!Report::isGuid($s)) throw new \InvalidArgumentException('Нужна ссылка из результата чтения.');
        return "guid'".$s."'";
    }
    public static function contains(string $field,string $value):string
    {
        return 'substringof('.self::string(strtr($value,['\\'=>'\\\\','%'=>'[%]','_'=>'[_]','['=>'[[]'])).', '.self::identifier($field).')';
    }
    public static function query(array $opts):string
    {
        $q=['$format'=>'json'];
        foreach (['select'=>'$select','filter'=>'$filter','orderby'=>'$orderby','top'=>'$top','skip'=>'$skip','expand'=>'$expand'] as $key=>$name) {
            if (isset($opts[$key])) $q[$name]=is_array($opts[$key])?implode(',',$opts[$key]):(string)$opts[$key];
        }
        if (!empty($opts['count'])) $q['$inlinecount']='allpages';
        return '?'.implode('&',array_map(static fn($k,$v)=>$k.'='.rawurlencode($v),array_keys($q),array_values($q)));
    }
    public static function readable(array $p):bool
    {
        return !str_starts_with($p['type'],'Collection(') && !in_array($p['type'],['Edm.Binary','Edm.Stream'],true)
            && !str_ends_with($p['name'],'_Base64Data') && !PublishedSchema::sensitive($p['name'])
            && !preg_match('/парол|password|секрет(?!ар)|secret(?!ar)|токен|token|ключ.*нспк/iu',$p['name']);
    }
    public static function field(array $e,string $name):array
    {
        self::identifier($name); $p=$e['properties'][$name]??null;
        if ($p===null || !self::readable($p)) throw new \InvalidArgumentException('Поля «'.$name.'» нет в читаемой схеме объекта.');
        return $p;
    }
    public static function day(string $v):bool
    {
        $d=\DateTimeImmutable::createFromFormat('!Y-m-d',$v);
        return $d!==false && $d->format('Y-m-d')===$v;
    }
    public static function condition(array $e,array $f,array $published):string
    {
        $name=$f['field']; $type=self::field($e,$name)['type']; $op=$f['op']; $v=$f['value'];
        $composite=isset($e['properties'][$name.'_Type']);
        $eq=in_array($op,['eq','ne'],true);
        if (!in_array($op,self::OPS,true)) throw new \InvalidArgumentException('Недопустимый оператор.');
        $bad=static function()use($name,$type):never { throw new \InvalidArgumentException('Недопустимый тип значения или оператор: '.$name.' ('.$type.').'); };
        if ($op==='contains') { if ($composite) throw new \InvalidArgumentException('Поле '.$name.' — составная ссылка. Найди объект, используй eq/ne и ref_…; type — имя опубликованного EntitySet (если не известен из ссылки). Не заменяй отбор поиском строки.'); if ($type!=='Edm.String'||!is_string($v)) $bad(); return self::contains($name,$v); }
        if ($type==='Edm.Guid') { if (!$eq||!is_string($v)) $bad(); $lit=self::guid($v); }
        elseif ($type==='Edm.DateTime') {
            if (!is_string($v) || !preg_match('/^\d{4}-\d{2}-\d{2}(?:T(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d)?$/D',$v) || !self::day(substr($v,0,10))) $bad();
            if (strlen($v)===10 && $eq) {
                $a=$op==='eq'?'ge':'lt'; $b=$op==='eq'?'le':'gt'; $join=$op==='eq'?'and':'or';
                return "($name $a datetime'{$v}T00:00:00' $join $name $b datetime'{$v}T23:59:59')";
            }
            $lit="datetime'".$v.(strlen($v)===10?(in_array($op,['le','gt'],true)?'T23:59:59':'T00:00:00'):'')."'";
        } elseif ($type==='Edm.Boolean') { if (!$eq||!is_bool($v)) $bad(); $lit=$v?'true':'false'; }
        elseif ($type==='Edm.String') {
            if (!is_string($v)) $bad();
            if ($composite && Report::isGuid(trim($v,'{}'))) {
                $target=$f['type']??'';
                if (!$eq||!isset($published[$target])) throw new \InvalidArgumentException('Поле '.$name.' — составная ссылка: нужен eq/ne и type с точным именем опубликованного EntitySet, если тип ссылки неизвестен.');
                self::identifier($target); $lit='cast('.self::guid($v).', '.self::string($target).')';
            } else $lit=self::string($v);
        } else {
            if ((!is_int($v)&&!is_float($v)) || !is_finite((float)$v)) $bad();
            $lit=json_encode($v,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION);
        }
        return "$name $op $lit";
    }
    public static function stableOrderBy(?string $order):string
    {
        return !$order?'Ref_Key asc':(preg_match('/\bRef_Key\b/',$order)?$order:$order.',Ref_Key asc');
    }
}

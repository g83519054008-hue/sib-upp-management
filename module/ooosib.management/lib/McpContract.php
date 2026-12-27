<?php
declare(strict_types=1);
namespace Sib\Management;

/** JSON Schema boundary replacing upstream Zod; no business or natural-language validation. */
final class McpContract
{
    public static function problem(mixed $v,array $s,string $path='arguments'):?array
    {
        $bad=static fn($reason)=>['field'=>$path,'reason'=>$reason];
        if (isset($s['anyOf'])) {
            foreach ($s['anyOf'] as $alt) if (self::problem($v,$alt,$path)===null) return null;
            return $bad('type');
        }
        $type=$s['type']??null;
        $valid=match($type) {
            'object'=>is_array($v)&&($v===[]||!array_is_list($v)),
            'array'=>is_array($v)&&array_is_list($v),
            'null'=>$v===null,'string'=>is_string($v),'boolean'=>is_bool($v),'integer'=>is_int($v),'number'=>is_int($v)||is_float($v),default=>false
        };
        if (!$valid) return $bad('type');
        if (isset($s['enum'])&&!in_array($v,$s['enum'],true)) return $bad('enum');
        if (is_string($v) && (strlen($v)>($s['maxLength']??2048))) return $bad('length');
        if (is_numeric($v)&&!is_string($v)&&($v<($s['minimum']??-INF)||$v>($s['maximum']??INF))) return $bad('range');
        if ($type==='object') {
            foreach ($s['required']??[] as $key) if (!array_key_exists($key,$v)) return ['field'=>$path.'.'.$key,'reason'=>'required'];
            $properties=(array)($s['properties']??[]);
            foreach ($v as $key=>$value) {
                if (!isset($properties[$key])) {
                    if (($s['additionalProperties']??false)===true) continue;
                    return ['field'=>$path.'.'.$key,'reason'=>'unknown_field'];
                }
                $p=self::problem($value,$properties[$key],$path.'.'.$key);if ($p!==null) return $p;
            }
        }
        if ($type==='array') {
            if (count($v)<($s['minItems']??0)||count($v)>($s['maxItems']??100)) return $bad('length');
            foreach ($v as $i=>$value) { $p=self::problem($value,$s['items'],$path.'.'.$i);if ($p!==null) return $p; }
        }
        return null;
    }
}

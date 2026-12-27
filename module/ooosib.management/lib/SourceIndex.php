<?php
declare(strict_types=1);
namespace Sib\Management;

/** Search the deployed allowlist. Offline metadata may enrich an alias but cannot authorize it. */
final class SourceIndex
{
    private const MODEL_FIELDS=['alias','kind','entity','function','description','fields','dimensions',
        'filter_fields','scope_fields','required_filters','aggregation_currency','sum_fields','fixed_filters','document_collection','metadata_types','relations','methodologies'];
    private array $entries=[];
    private array $terms=[];

    public function __construct(array $sources,array $metadata=[])
    {
        foreach ($sources as $kind=>$group) {
            foreach ($group as $alias=>$source) {
                $this->entries[$alias]=['alias'=>$alias,'kind'=>$kind]+$source;
                $this->entries[$alias]['scope_fields']=[];
                foreach (OData::NAMED_SCOPE_FIELDS as $role=>$field) {
                    $mapped=OData::scopeField($role,$field,$source);
                    if ($mapped!==null) { $this->entries[$alias]['scope_fields'][$role]=$mapped; }
                }
                $this->terms[$alias]=self::words($alias.' '.$source['description'].' '.implode(' ',array_keys($source['fields']))
                    .' '.implode(' ',$metadata[$alias]['terms']??[]));
                if (isset($metadata[$alias]['fields'])) {
                    $this->entries[$alias]['metadata_types']=array_intersect_key($metadata[$alias]['fields'],$source['fields']);
                }
                if (isset($metadata[$alias]['relations'])) {
                    $this->entries[$alias]['relations']=array_slice(array_intersect_key($metadata[$alias]['relations'],$source['fields']),0,12);
                }
                if (isset($metadata[$alias]['methodologies']) && is_array($metadata[$alias]['methodologies'])) {
                    $this->entries[$alias]['methodologies']=array_slice($metadata[$alias]['methodologies'],0,4);
                }
            }
        }
    }

    public function search(string $query): array
    {
        $words=self::words($query);
        $scores=[];
        foreach ($this->terms as $alias=>$terms) {
            $score=count(array_intersect($words,$terms));
            if ($score>0) { $scores[$alias]=$score; }
        }
        arsort($scores);
        return array_map(fn(string $alias):array=>array_intersect_key($this->entries[$alias],
            array_flip(['alias','description','kind','function'])),array_slice(array_keys($scores),0,8));
    }

    public function describe(string $alias): ?array
    {
        return $this->entries[$alias]??null;
    }

    public function describeForModel(string $alias):?array
    {
        $entry=$this->describe($alias);
        return $entry===null?null:array_intersect_key($entry,array_flip(self::MODEL_FIELDS));
    }

    public static function loadInstalled(): array
    {
        $path='/etc/sib-upp-management/upp13.metadata-index.json';
        if (!is_file($path) || is_link($path) || !is_readable($path)
            || (fileperms($path)&0027) || filesize($path)>1_000_000) {
            return [];
        }
        try {
            $data=json_decode((string)file_get_contents($path),true,32,JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }
        return ($data['version']??null)===1 && is_array($data['sources']??null)?$data['sources']:[];
    }

    private static function words(string $value): array
    {
        $value=preg_replace('/(?<=[а-яёa-z0-9])(?=[А-ЯЁA-Z])/u',' ',$value)??$value;
        return array_values(array_unique(preg_split('/[^\pL\pN]+/u',mb_strtolower($value),-1,PREG_SPLIT_NO_EMPTY)?:[]));
    }
}

<?php
declare(strict_types=1);
use Sib\Management\{OData,Transport,UpstreamError};

foreach (['Config','Transport','OData'] as $name) {
    require_once __DIR__.'/../module/ooosib.management/lib/'.$name.'.php';
}

final class ScopeMatrixTransport implements Transport
{
    public array $queries=[];
    public function __construct(private ?Transport $live) {}

    public function json(string $method,string $url,array $headers,?array $body=null,?array $basic=null): array
    {
        if ($method!=='GET') { throw new RuntimeException('Scope probe attempted a write'); }
        parse_str((string)parse_url($url,PHP_URL_QUERY),$query);
        $this->queries[]=$query;
        return $this->live?->json($method,$url,$headers,$body,$basic) ?? ['value'=>[]];
    }
}

/** Verify the production PHP request builder against every configured source. */
function scopeMatrix(array $settings,?Transport $live=null): array
{
    $probe=new ScopeMatrixTransport($live);
    $synthetic='235d8c88-094f-4ca0-8502-ad4d2df0b3dd';
    $wrong='92c34241-19d1-46f8-aa82-9a7afff9cb7d';
    $day=date('Y-m-d',strtotime('yesterday'));
    $ok=0; $blocked=0; $transportErrors=[];
    foreach (($settings['sources'] ?? [])+($settings['virtual_sources'] ?? []) as $alias=>$source) {
        $virtual=isset($source['function']);
        $types=$virtual?$source['filter_fields']:array_intersect_key($source['fields'],array_flip($source['filter_fields']));
        $field=array_search('guid',$types,true);
        if ($field===false) { throw new RuntimeException('No GUID field to test '.$alias); }
        $required=array_values(array_unique([$field,...array_keys(array_intersect_key(
            array_filter($types,static fn(string $type): bool=>$type==='guid'),array_flip($source['required_filters'] ?? [])
        ))]));
        $filters=array_map(static fn(string $f): array=>['field'=>$f,'op'=>'eq','value'=>$synthetic],$required);
        $planned=array_fill_keys($required,$synthetic);
        if ($alias==='payments_by_project') {
            $required[]='ПриходРасход';
            $filters[]=['field'=>'ПриходРасход','op'=>'eq','value'=>'Расход'];
            $planned['ПриходРасход']='Расход';
        }
        if (($source['document_collection'] ?? false) || $alias==='settlement_movements') {
            $date=$alias==='settlement_movements'?'Period':'Date';
            $filters[]=['field'=>$date,'op'=>'ge','value'=>$day.'T00:00:00'];
            $filters[]=['field'=>$date,'op'=>'le','value'=>$day.'T00:00:00'];
            $filters[]=$alias==='settlement_movements'?['field'=>'Active','op'=>'eq','value'=>true]
                :['field'=>'DeletionMark','op'=>'eq','value'=>false];
        }
        if ($alias==='settlement_documents') { $filters[]=['field'=>'УпрУчет','op'=>'eq','value'=>true]; }
        $client=new OData($probe,$settings);
        $client->requireReportScope($planned);
        $fields=[array_key_first($source['fields'])];
        $read=static fn(array $where): array=>$virtual?
            $client->readVirtual($alias,$fields,$where,$source['function']==='Balance'?'':$day,$day,1)
            :$client->read($alias,$fields,$where,1);
        $unsafe=[];
        foreach ($required as $i=>$requiredField) {
            $unsafe[]=array_values(array_diff_key($filters,[$i=>true]));
            $unsafe[]=array_replace($filters,[$i=>['field'=>$requiredField,'op'=>'eq','value'=>$requiredField==='ПриходРасход'?'Приход':$wrong]]);
            $unsafe[]=array_replace($filters,[$i=>['field'=>$requiredField,'op'=>'ne','value'=>$planned[$requiredField]]]);
            $unsafe[]=[...$filters,$filters[$i]];
        }
        foreach ($unsafe as $where) {
            $before=count($probe->queries);
            try { $read($where); }
            catch (InvalidArgumentException $expected) {
                if (count($probe->queries)===$before && str_contains($expected->getMessage(),'планом отчёта')) {
                    $blocked++;
                    continue;
                }
            }
            throw new RuntimeException('Scope validation did not block '.$alias);
        }
        try { $read($filters); }
        catch (UpstreamError $error) { $transportErrors[$alias]=$error->reason; }
        $query=$probe->queries[array_key_last($probe->queries)] ?? [];
        $condition=$query[$virtual?'Condition':'$filter'] ?? '';
        $literal=$virtual?"guid''$synthetic''":"guid'$synthetic'";
        $missing=array_filter($required,static function(string $f)use($condition,$literal,$alias):bool {
            $expected=match (true) {
                $f==='ПриходРасход'=>"''Расход''",
                $f==='Проект' && $alias==='purchases_by_project_product'=>"cast($literal, ''Catalog_Проекты'')",
                default=>$literal,
            };
            return !str_contains($condition,$f.' eq '.$expected);
        });
        if ($missing!==[] || ($query['$top'] ?? null)!=='2') {
            throw new RuntimeException('Required scope absent in the wire request for '.$alias);
        }
        $ok++;
    }
    return ['wire_verified'=>$ok,'blocked_before_transport'=>$blocked,'transport_errors'=>$transportErrors];
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '')===__FILE__) {
    $profile=json_decode(file_get_contents(__DIR__.'/../config/upp13.sources.json'),true,64,JSON_THROW_ON_ERROR);
    $settings=['base_url'=>'https://odata.example.invalid/standard.odata','username'=>'read','password'=>'fake','max_rows'=>2]+$profile;
    $result=scopeMatrix($settings);
    if ($result!==['wire_verified'=>72,'blocked_before_transport'=>320,'transport_errors'=>[]]) {
        throw new RuntimeException('Unexpected profile scope matrix');
    }
    echo "PASS 72 compiled scoped GETs and 320 rejected predicate mutations\n";
}

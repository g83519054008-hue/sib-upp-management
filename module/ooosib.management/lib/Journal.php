<?php
declare(strict_types=1);
namespace Sib\Management;

final class Journal
{
    public readonly string $requestId;

    public function __construct(private string $dir=Queue::DIR)
    {
        $this->requestId=bin2hex(random_bytes(12));
    }

    public function event(string $stage,string $code,int $started,?array $usage=null,?array $source=null,?int $durationMs=null): void
    {
        if (!preg_match('/^[a-z_]{1,28}$/D',$stage) || !preg_match('/^[a-z_]{1,28}$/D',$code)) { return; }
        $path=$this->dir.'/trace-'.gmdate('Y-m-d').'.jsonl';
        if (is_link($path)) { return; }
        $row=['request_id'=>$this->requestId,'at'=>gmdate('c'),'stage'=>$stage,'code'=>$code,
            'duration_ms'=>$durationMs ?? (int)((hrtime(true)-$started)/1000000)];
        foreach (['prompt_tokens','completion_tokens','total_tokens'] as $name) {
            $row[$name]=is_int($usage[$name] ?? null) && $usage[$name]>=0 ? $usage[$name] : null;
        }
        if (is_string($source['alias'] ?? null) && preg_match('/^[a-z][a-z0-9_]{0,47}$/D',$source['alias'])
            && is_int($source['rows'] ?? null) && $source['rows']>=0 && is_bool($source['partial'] ?? null)) {
            $row+=['source'=>$source['alias'],'row_count'=>$source['rows'],'partial'=>$source['partial']];
            $fields=array_values(array_unique(array_filter($source['filter_fields'] ?? [],
                static fn(mixed $field): bool=>is_string($field) && preg_match('/^[\pL_][\pL\pN_]{0,63}$/uD',$field)===1)));
            if ($fields!==[]) { $row['filter_fields']=array_slice($fields,0,12); }
        }
        // The spool already has restrictive ownership. Journal problems never affect delivery.
        $handle=@fopen($path,'ab');
        if ($handle===false) { return; }
        try {
            if (!flock($handle,LOCK_EX)) { return; }
            if (!@chmod($path,0600)) { return; }
            if ((fstat($handle)['size'] ?? PHP_INT_MAX)<2097152) {
                fwrite($handle,json_encode($row,JSON_THROW_ON_ERROR)."\n");
            }
        } finally { fclose($handle); }
    }

    public function prune(): void
    {
        foreach (glob($this->dir.'/trace-*.jsonl') ?: [] as $path) {
            if (!is_link($path) && is_file($path) && preg_match('/^trace-\d{4}-\d{2}-\d{2}\.jsonl$/D',basename($path))
                && filemtime($path)<time()-86400*14) { @unlink($path); }
        }
    }
}

final class JournalTransport implements TimedTransport, MetadataTransport
{
    public function __construct(private Transport $inner,private Journal $journal,private string $stage) {}

    public function json(string $method,string $url,array $headers,?array $body=null,?array $basic=null): array
    {
        return $this->track(fn():array=>$this->inner->json($method,$url,$headers,$body,$basic));
    }

    public function jsonWithin(int $milliseconds,string $method,string $url,array $headers,?array $body=null,?array $basic=null):array
    {
        return $this->track(fn():array=>$this->inner instanceof TimedTransport
            ? $this->inner->jsonWithin($milliseconds,$method,$url,$headers,$body,$basic)
            : $this->inner->json($method,$url,$headers,$body,$basic));
    }

    public function metadata(string $url,array $basic): string
    {
        $started=hrtime(true);
        try {
            if (!$this->inner instanceof MetadataTransport) { throw new UpstreamError('not_found','1С'); }
            $result=$this->inner->metadata($url,$basic);
            $this->journal->event('odata_metadata','ok',$started);
            return $result;
        } catch (\Throwable $e) {
            $this->journal->event('odata_metadata',$e instanceof UpstreamError?$e->reason:'error',$started);
            throw $e;
        }
    }

    private function track(\Closure $request):array
    {
        $started=hrtime(true);
        try {
            $result=$request();
            $this->journal->event($this->stage,'ok',$started,is_array($result['usage'] ?? null)?$result['usage']:null);
            return $result;
        } catch (\Throwable $error) {
            $this->journal->event($this->stage,$error instanceof UpstreamError ? $error->reason : 'error',$started);
            throw $error;
        }
    }
}

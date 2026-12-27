<?php
declare(strict_types=1);
namespace Sib\Management;

/** Durable local spool. One worker, atomic writes, no retry after uncertain delivery. */
final class Queue
{
    public const DIR = '/var/lib/sib-upp-management';
    public function __construct(private string $dir = self::DIR,private ?\Closure $contextClockMs=null)
    {
        if (!is_dir($dir) || is_link($dir) || !is_writable($dir) || (fileperms($dir) & 0027)) {
            throw new \RuntimeException('Queue directory missing or unsafe');
        }
    }

    public function lock(string $name, bool $nonblocking = false)
    {
        if (!in_array($name,['queue','worker'],true)) { throw new \InvalidArgumentException('Invalid lock'); }
        $f = fopen($this->dir . '/' . $name . '.lock','c');
        if (!$f || !flock($f, LOCK_EX | ($nonblocking ? LOCK_NB : 0))) {
            if ($f) { fclose($f); }
            return false;
        }
        chmod($this->dir . '/' . $name . '.lock',0660);
        return $f;
    }

    private function path(int $id): string
    {
        if ($id < 1) { throw new \InvalidArgumentException('Invalid message ID'); }
        return $this->dir . '/job-' . $id . '.json';
    }

    private function dialoguePath(int $user,int $bot,int $chat): string
    {
        if (min($user,$bot,$chat)<1) { throw new \InvalidArgumentException('Invalid dialogue'); }
        return $this->dir.'/report-'.$user.'-'.$bot.'-'.$chat.'.json';
    }

    /** The worker lock serializes readers and writers. Only older messages can supply context. */
    public function reportState(int $user,int $bot,int $chat,int $before): ?array
    {
        $context=$this->reportContext($user,$bot,$chat,$before);
        return $context['plan'] ?? null;
    }

    private function dialogueRecord(string $path): ?array
    {
        clearstatcache(true,$path);
        if (is_link($path) || !is_file($path) || filesize($path)>8192) { return null; }
        $value = json_decode((string)file_get_contents($path),true,32);
        return is_array($value) && is_int($value['message'] ?? null) ? $value : null;
    }

    private function contextNow(): int { return $this->contextClockMs!==null ? ($this->contextClockMs)() : self::nowMs(); }

    private static function nowMs(): int { return (int)floor(microtime(true)*1000); }

    public function contextForRequest(array $job,int $chat,bool $continuation,?int $queuedAtMs,?string $choiceText=null): array
    {
        if ($continuation) {
            return $this->reportContext($job['user'],$job['bot'],$chat,$job['id'],$queuedAtMs);
        }
        if ($choiceText!==null) {
            $context=$this->reportContext($job['user'],$job['bot'],$chat,$job['id'],$queuedAtMs);
            if ($context['status']==='clarification' &&
                ReportRequest::catalogueChoice($choiceText,$context['plan']['choice']['names']??[])!==null) {
                return $context;
            }
        }
        $this->resetReportState($job['user'],$job['bot'],$chat,$job['id']);
        return ['status'=>'new'];
    }

    public function reportContext(int $user,int $bot,int $chat,int $before,?int $queuedAtMs=null): array
    {
        $path=$this->dialoguePath($user,$bot,$chat);
        $value=$this->dialogueRecord($path);
        if ($value===null) { return ['status'=>'missing']; }
        if ($value['message']>=$before) { return ['status'=>'superseded']; }
        $kind=$value['kind'] ?? null;
        if (in_array($kind,['reset','expired'],true)) { return ['status'=>$kind]; }
        $now=$this->contextNow();
        if (!is_int($value['expires_ms'] ?? null) || $value['expires_ms']<=$now) {
            $this->writeDialogue($path,['message'=>$value['message'],'kind'=>'expired','saved_ms'=>$now]);
            return ['status'=>'expired'];
        }
        if ($queuedAtMs!==null && $value['saved_ms']>$queuedAtMs) { return ['status'=>'superseded']; }
        if (!is_array($value['plan'] ?? null) || $value['plan']===[]) { return ['status'=>'missing']; }
        return ['status'=>$kind,'plan'=>$value['plan']];
    }

    public function saveReportState(int $user,int $bot,int $chat,int $message,array $plan,string $kind='report',int $ttl=900): void
    {
        if (!in_array($kind,['report','clarification'],true) || $ttl<1 || $ttl>3600 || $plan===[]) {
            throw new \InvalidArgumentException('Invalid report context');
        }
        $path = $this->dialoguePath($user,$bot,$chat);
        if (is_link($path) || $message<1) { throw new \RuntimeException('Invalid report state'); }
        $current=$this->dialogueRecord($path);
        if (($current['message'] ?? 0)>$message) { return; }
        // A selected project is required by deictic follow-ups. Other catalogue matches
        // may be resolved afresh. Persist only the binding associated with this plan.
        $project=$plan['resolved']['projects']??null;
        $input=$project['input']??null;
        $name=$project['match']['name']??null;
        $ref=$project['match']['ref_key']??null;
        $selected=$plan['scopes']['projects']??null;
        unset($plan['resolved'],$plan['project_draft']['resolved']);
        if (is_string($input) && $input!=='' && mb_strlen($input)<=100 &&
            is_string($name) && $name!=='' && mb_strlen($name)<=256 && Report::isGuid($ref) &&
            $selected===$input) {
            $plan['resolved']['projects']=['input'=>$input,'match'=>['name'=>$name,'ref_key'=>$ref]];
        }
        $now=$this->contextNow();
        $this->writeDialogue($path,['message'=>$message,'kind'=>$kind,'saved_ms'=>$now,'expires_ms'=>$now+$ttl*1000,'plan'=>$plan]);
    }

    private function writeDialogue(string $path,array $state): void
    {
        $temp = tempnam($this->dir,'report-temp-');
        if ($temp===false) { throw new \RuntimeException('Cannot write report state'); }
        try {
            $payload = json_encode($state,JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            if (strlen($payload)>8192 || !chmod($temp,0600) || file_put_contents($temp,$payload)!==strlen($payload) || !rename($temp,$path)) {
                throw new \RuntimeException('Cannot write report state');
            }
        } finally { if (is_file($temp)) { unlink($temp); } }
    }

    public function resetReportState(int $user,int $bot,int $chat,int $message): void
    {
        $path=$this->dialoguePath($user,$bot,$chat);
        if (is_link($path) || $message<1) { throw new \RuntimeException('Invalid report state'); }
        if (($this->dialogueRecord($path)['message'] ?? 0)>$message) { return; }
        $this->writeDialogue($path,['message'=>$message,'kind'=>'reset','saved_ms'=>$this->contextNow()]);
    }

    private function write(array $job): void
    {
        $path = $this->path($job['id']);
        $tmp = tempnam($this->dir,'tmp-');
        if (!$tmp) { throw new \RuntimeException('Cannot create queue temp file'); }
        try {
            $bytes = json_encode($job,JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            if (!chmod($tmp,0660) || file_put_contents($tmp,$bytes) !== strlen($bytes) || !rename($tmp,$path)) {
                throw new \RuntimeException('Queue write failed');
            }
        } finally { if (is_file($tmp)) { unlink($tmp); } }
    }

    private function read(string $path): array
    {
        $job = json_decode((string)file_get_contents($path),true,32,JSON_THROW_ON_ERROR);
        if (!is_array($job)) { throw new \RuntimeException('Invalid job'); }
        return $job;
    }

    private function files(): array { return glob($this->dir . '/job-*.json') ?: []; }

    public function diagnosticCounts(): array
    {
        $counts = ['pending'=>0,'running'=>0,'sending'=>0,'uncertain'=>0,'invalid'=>0];
        foreach ($this->files() as $path) {
            try { $state = $this->read($path)['state'] ?? 'invalid'; }
            catch (\Throwable) { $state = 'invalid'; }
            if (is_string($state) && isset($counts[$state])) { $counts[$state]++; }
        }
        return $counts;
    }

    /** Called under the worker lock. Prevents repeated probes from loading 1C. */
    public function reserveCheck(): bool
    {
        $path=$this->dir.'/last-diagnostic-check';
        if (is_link($path)) { return false; }
        if (is_file($path) && time()-filemtime($path)<60) { return false; }
        return touch($path) && chmod($path,0600);
    }

    public function enqueue(int $message, int $user, int $bot): bool
    {
        $l = $this->lock('queue');
        if (!$l) { throw new \RuntimeException('Queue lock failed'); }
        try {
            if (file_exists($this->path($message))) { return false; }
            $pending = 0;
            foreach ($this->files() as $path) {
                if (in_array($this->read($path)['state'],['pending','running','sending'],true) && ++$pending >= 100) {
                    throw new \RuntimeException('Queue full');
                }
            }
            $this->write(['id'=>$message,'user'=>$user,'bot'=>$bot,'state'=>'pending','attempts'=>0,
                'created'=>time(),'created_ms'=>self::nowMs(),'updated'=>time()]);
            return true;
        } finally { fclose($l); }
    }

    public function recover(): void
    {
        $l = $this->lock('queue');
        if (!$l) { throw new \RuntimeException('Queue lock failed'); }
        try {
            $this->pruneReportContext();
            foreach ($this->files() as $path) {
                $j = $this->read($path);
                if ($j['state'] === 'sending') {
                    $j['state'] = 'uncertain'; $j['updated'] = time(); $this->write($j);
                } elseif ($j['state'] === 'running') {
                    $j['state'] = $j['attempts'] < 2 ? 'pending' : 'failed'; $j['updated'] = time(); $this->write($j);
                } elseif (in_array($j['state'],['done','failed','cancelled','uncertain'],true) && time()-$j['updated'] > 86400*30) {
                    unlink($path);
                }
            }
        } finally { fclose($l); }
    }

    public function next(): ?array
    {
        $l = $this->lock('queue');
        if (!$l) { throw new \RuntimeException('Queue lock failed'); }
        try {
            $paths = $this->files();
            usort($paths,static fn($a,$b)=>strnatcmp($a,$b));
            foreach ($paths as $path) {
                $j = $this->read($path);
                if ($j['state'] === 'pending') {
                    if ($j['created'] < time()-3600) { $j['state']='cancelled'; $j['updated']=time(); $this->write($j); continue; }
                    $j['state']='running'; $j['attempts']++; $j['updated']=time(); $j['claimed_ms']=self::nowMs(); $this->write($j);
                    return $j;
                }
            }
            return null;
        } finally { fclose($l); }
    }

    private function pruneReportContext(): void
    {
        $now=$this->contextNow();
        foreach (glob($this->dir.'/report-*-*-*.json') ?: [] as $path) {
            $record=$this->dialogueRecord($path);
            if ($record===null) { continue; }
            if (!in_array($record['kind'] ?? null,['expired','reset'],true) && ($record['expires_ms'] ?? 0)<=$now) {
                $this->writeDialogue($path,['message'=>$record['message'],'kind'=>'expired','saved_ms'=>$now]);
            } elseif (in_array($record['kind'] ?? null,['expired','reset'],true) && ($record['saved_ms'] ?? 0)<$now-30*86400*1000) {
                unlink($path);
            }
        }
    }

    public function transition(array $j, string $state): array
    {
        $allowed = ['running'=>['pending','sending','cancelled','failed'],'sending'=>['done','uncertain']];
        if (!in_array($state,$allowed[$j['state']] ?? [],true)) { throw new \LogicException('Invalid queue transition'); }
        $l = $this->lock('queue');
        if (!$l) { throw new \RuntimeException('Queue lock failed'); }
        try {
            $old = $this->read($this->path($j['id']));
            if ($old['state'] !== $j['state'] || $old['attempts'] !== $j['attempts']) { throw new \RuntimeException('Queue state conflict'); }
            $j['state']=$state; $j['updated']=time(); $this->write($j);
            return $j;
        } finally { fclose($l); }
    }
}

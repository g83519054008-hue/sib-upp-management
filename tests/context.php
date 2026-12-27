<?php
declare(strict_types=1);
use Sib\Management\{Config,Diagnostics,Queue};

foreach (['Config','Queue','CapabilityGate','Report','DocumentCatalog','ReportRequest','Diagnostics'] as $name) {
    require_once __DIR__.'/../module/ooosib.management/lib/'.$name.'.php';
}
function contextCheck(bool $ok,string $label): void
{
    if (!$ok) { throw new RuntimeException($label); }
}

$cfg=Config::fromEnvText('');
contextCheck($cfg['context']===['clarification'=>900,'report'=>900],'Defaults');
$cfg=Config::fromEnvText("SIB_CLARIFICATION_TTL=400\nSIB_REPORT_CONTEXT_TTL=1234");
contextCheck($cfg['context']===['clarification'=>400,'report'=>1234],'Independent validated TTL settings');
foreach (['0','3601','1.5','-1','900s'] as $invalid) {
    try { Config::fromEnvText('SIB_REPORT_CONTEXT_TTL='.$invalid); }
    catch (RuntimeException) { continue; }
    throw new RuntimeException('Invalid TTL accepted');
}

$now=1_800_000_000_000;
$clock=static function()use(&$now): int { return $now; };
$dir=sys_get_temp_dir().'/sib-context-'.bin2hex(random_bytes(6));
mkdir($dir,0700);
try {
    $queue=new Queue($dir,$clock);
    $worker=$queue->lock('worker',true);
    contextCheck(is_resource($worker) && (new Queue($dir))->lock('worker',true)===false,'Exactly one worker lock');
    $p=[];
    foreach ([11,22,33] as $idx=>$user) {
        $p[$user]=['domain'=>'settlements','period'=>['2026-01-01','2026-12-22'],
            'detail'=>'organizations','scopes'=>['counterparties'=>'Demo '.$idx],
            'required_scopes'=>['counterparties'=>'Demo '.$idx],'origin_message'=>10+$idx];
        $queue->enqueue(10+$idx,$user,88);
    }
    $jobs=[];
    foreach ([11,22,33] as $idx=>$user) {
        $j=$queue->next();
        contextCheck(is_array($j) && $j['id']===10+$idx && $j['user']===$user && $j['claimed_ms']>=$j['created_ms'],'FIFO and timestamps');
        $queue->saveReportState($user,88,$user+100,$j['id'],$p[$user],$idx===0?'clarification':'report',
            $user===33?1200:900);
        $jobs[]=$queue->transition($queue->transition($j,'sending'),'done');
    }
    contextCheck($queue->next()===null && !$queue->enqueue(11,22,88),'Clarification releases queue and jobs remain deduplicated');
    contextCheck($queue->reportContext(11,88,111,30,$now-1)['status']==='superseded','Queued answer predating state is not bound to it');
    contextCheck($queue->reportContext(11,88,111,9)['status']==='superseded','Older job cannot obtain newer state');
    contextCheck($queue->reportState(11,89,111,30)===null && $queue->reportState(11,88,122,30)===null,'Bot and chat namespaces');
    $now+=899_000;
    contextCheck($queue->reportContext(11,88,111,30)['status']==='clarification' &&
        $queue->reportContext(22,88,122,30)['status']==='report','Both state types valid at 899 seconds');
    foreach (['/status','/check','/help'] as $command) {
        contextCheck(Diagnostics::command($command)!==null,'Service command is not a continuation');
    }
    $queue->saveReportState(11,88,111,30,$p[11],'report');
    $now+=1000;
    contextCheck($queue->reportContext(22,88,122,32)['status']==='expired','Report expires at exactly 900 seconds');
    $record=file_get_contents($dir.'/report-22-88-122.json');
    contextCheck(!str_contains($record,'Demo') && !str_contains($record,'plan'),'Expired state drops payload');
    contextCheck($queue->reportState(11,88,111,31)===$p[11] && $queue->reportState(33,88,133,32)===$p[33],
        'Successful clarification renews only its own context and keeps original scopes');
    $queue->resetReportState(11,88,111,31);
    $queue->saveReportState(11,88,111,30,$p[11]);
    contextCheck($queue->reportContext(11,88,111,32)['status']==='reset' &&
        $queue->reportState(33,88,133,32)===$p[33],'Individual reset and older write barrier');
    $now+=301_000;
    fclose($worker);
    $afterRestart=new Queue($dir,$clock);
    $afterRestart->recover();
    contextCheck($afterRestart->reportContext(33,88,133,32)['status']==='expired','Restart does not restore expired context');
    $afterRestart->saveReportState(33,88,133,34,['domain'=>'purchases'],'clarification',900);
    $now+=899_000;
    contextCheck($afterRestart->reportContext(33,88,133,35)['status']==='clarification','Clarification valid at 899 seconds');
    $now+=1000;
    contextCheck($afterRestart->reportContext(33,88,133,35)['status']==='expired','Clarification rejected at 900 seconds, even after queue wait');
    $afterRestart->saveReportState(33,88,133,35,['domain'=>'sales']);
    contextCheck($afterRestart->reportState(33,88,133,36)===['domain'=>'sales'],'Independent new report works after expiration');
    $pending=$p[11]+['choice'=>['catalog'=>'counterparties','names'=>['Север ООО','Север АО']]];
    $afterRestart->saveReportState(11,88,111,40,$pending,'clarification');
    $choiceJob=['user'=>11,'bot'=>88,'id'=>41];
    $chosen=$afterRestart->contextForRequest($choiceJob,111,false,null,'„север ООО“');
    contextCheck(($chosen['plan']??null)===$pending &&
        \Sib\Management\ReportRequest::catalogueChoice('„север ООО“',$pending['choice']['names'])==='Север ООО',
        'Typing an exact offered name uses the saved clarification with all of its fields');
    contextCheck($afterRestart->contextForRequest(['user'=>22,'bot'=>88,'id'=>41],111,false,null,'Север ООО')['status']==='new',
        'An offered name cannot retrieve another user’s clarification');
    contextCheck($afterRestart->contextForRequest($choiceJob,111,false,null,'Север')['status']==='new' &&
        $afterRestart->reportState(11,88,111,42)===null,'A partial name cannot select a saved option or leak an old plan');
} finally {
    foreach (glob($dir.'/*') ?: [] as $path) { unlink($path); }
    rmdir($dir);
}
echo "PASS separate TTLs, 899/900 boundaries, FIFO, isolated contexts for three users, reset and recovery\n";

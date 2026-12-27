<?php
declare(strict_types=1);

$parallelDir = sys_get_temp_dir().'/sib-queue-parallel-'.bin2hex(random_bytes(6));
mkdir($parallelDir,0700);
$jobs = [];
try {
    $jobCode = <<<'PHP'
    require $argv[1];
    $queue = new \Sib\Management\Queue($argv[2]);
    $user = (int)$argv[3];
    for ($i=1; $i<=6; $i++) {
        $queue->enqueue($user*100+$i,$user,99);
        $queue->enqueue(1,11,99);
    }
    PHP;
    foreach ([11,22,33] as $user) {
        $process = proc_open([PHP_BINARY,'-r',$jobCode,__DIR__.'/../module/ooosib.management/lib/Queue.php',
            $parallelDir,(string)$user],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
        if (!is_resource($process)) { throw new RuntimeException('Cannot start queue test child'); }
        fclose($pipes[0]);
        $jobs[] = [$process,$pipes];
    }
    foreach ($jobs as $key=>[$process,$pipes]) {
        foreach ([$pipes[1],$pipes[2]] as $pipe) { stream_get_contents($pipe); fclose($pipe); }
        unset($jobs[$key]);
        if (proc_close($process)!==0) { throw new RuntimeException('Queue test child failed'); }
    }
    $parallelQueue = new \Sib\Management\Queue($parallelDir);
    $actual = [];
    while ($job = $parallelQueue->next()) {
        $actual[] = $job['id'];
        $job = $parallelQueue->transition($job,'sending');
        $parallelQueue->transition($job,'done');
    }
    $expected = [1];
    foreach ([11,22,33] as $user) {
        for ($i=1; $i<=6; $i++) { $expected[] = $user*100+$i; }
    }
    check($actual===$expected,'parallel producers preserve all distinct jobs and deduplicate the same IM event');
    $parallelQueue->recover();
    check($parallelQueue->next()===null,'completed jobs do not reappear after recovery');
} finally {
    foreach ($jobs as [$process,$pipes]) {
        foreach ([$pipes[1],$pipes[2]] as $pipe) { if (is_resource($pipe)) { fclose($pipe); } }
        proc_close($process);
    }
    foreach (glob($parallelDir.'/*') ?: [] as $path) { unlink($path); }
    rmdir($parallelDir);
}

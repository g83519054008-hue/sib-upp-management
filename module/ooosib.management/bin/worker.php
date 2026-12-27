<?php
declare(strict_types=1);
use Sib\Management\{Bot,Config,CurlTransport,Diagnostics,Excel,Journal,JournalTransport,OData,Queue,UpstreamError};

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
foreach (['curl','mbstring','bcmath'] as $ext) {
    if (!extension_loaded($ext)) { fwrite(STDERR,"Не установлено расширение PHP: $ext\n"); exit(2); }
}
require_once dirname(__DIR__) . '/lib/Config.php';
try {
    // IM включает абсолютные ссылки Disk в события Pull. Установите доверенный HTTPS-адрес
    // до формирования контекста CLI-запроса Битриксом.
    $_SERVER = array_replace($_SERVER,Config::portalServerVars(Config::load()));
} catch (Throwable) {
    error_log('ooosib.management: portal origin unavailable for CLI file links');
}
require __DIR__ . '/bootstrap.php';
if (!\Bitrix\Main\Loader::includeModule('im') || !\Bitrix\Main\Loader::includeModule('ooosib.management')) {
    fwrite(STDERR,"Модуль не установлен\n"); exit(2);
}
$queue = new Queue();
$lock = $queue->lock('worker',true);
if (!$lock) { fwrite(STDERR,"Обработчик уже запущен\n"); exit(0); }
try {
    $queue->recover();
    (new Journal())->prune();
    $workerStarted = (int)($_SERVER['REQUEST_TIME'] ?? time());
    $started = time(); $done = 0;
    while (time()-$started < 300 && $done < 10) {
        $job = $queue->next();
        if (!$job) {
            if (($argv[2] ?? '') === '--once') { break; }
            sleep(2); continue;
        }
        $done++;
        $startedJob=hrtime(true);
        $journal=new Journal();
        $enqueued=$job['created_ms'] ?? $job['created']*1000;
        $journal->event('queue_wait','ok',$startedJob,durationMs:max(0,$job['claimed_ms']-$enqueued));
        $result = null; $contents = null; $guard = null;
        $contextToSave=null; $contextToInvalidate=null; $chat=null;
        try {
            $cfg = Config::load();
            $fingerprint = hash('sha256',serialize($cfg));
            $message = Bot::message($job,$cfg);
            $guard = static function () use ($job,$fingerprint): void {
                $fresh = Config::load();
                if (hash('sha256',serialize($fresh)) !== $fingerprint) { throw new DomainException('Configuration changed'); }
                Bot::message($job,$fresh);
            };
            $guard();
            Bot::typing($job);
            $text=(string)$message->getMessage();
            $diagnostic=Diagnostics::command($text);
            if ($diagnostic!==null) {
                $admin=Bot::diagnosticAdmin($cfg,$job['user']);
                $journal->event('command',$diagnostic,$startedJob);
                if ($diagnostic==='reset') {
                    $queue->resetReportState($job['user'],$job['bot'],(int)$message->getChatId(),$job['id']);
                    $result=['text'=>'Контекст отчёта сброшен. Переписка сохранена.','attachment'=>null];
                    $journal->event('dialogue','reset',$startedJob);
                } elseif ($diagnostic==='check' && $admin && !$queue->reserveCheck()) {
                    $result=['text'=>'Повторная проверка доступна через минуту.','attachment'=>null];
                } else {
                    $result=Diagnostics::answer($diagnostic,$admin,Diagnostics::probes($cfg,$queue,
                        new JournalTransport(new CurlTransport(8),$journal,'ai_api'),
                        new JournalTransport(new CurlTransport(15),$journal,'odata_get'),
                        (string)\Bitrix\Main\ModuleManager::getVersion(Config::MODULE),$workerStarted),$journal,$cfg['context']??[]);
                    $contents=$result['bytes'] ?? null;
                }
            } else {
            $chat = (int)$message->getChatId();
            $context=$queue->reportContext($job['user'],$job['bot'],$chat,$job['id'],$enqueued);
            $state=$context['plan'] ?? null;
            if ($state!==null) {
                $journal->event('dialogue',isset($state['resolved']['projects']['match']['ref_key'])
                    ?'project_restored':$context['status'],$startedJob);
            }
            $odataHttp=new JournalTransport(new CurlTransport(25),$journal,'odata_get');
            $odata = !empty($cfg['odata']['virtual_sources'])?new OData($odataHttp,$cfg['odata'],$journal):null; // Optional verified calculations only.
            $reader=new \Sib\Management\McpReader($odataHttp,$cfg['odata'],Queue::DIR);
            $tools=new \Sib\Management\McpToolAdapter($reader,$odata);
            $aiHttp=new JournalTransport(new CurlTransport(45),$journal,'ai_api');
            $result=(new \Sib\Management\McpGateway($aiHttp,$cfg['ai'],$tools,$journal))->answer($text,$guard,$state);
            if (($result['context_mode']??null)==='new') {
                $guard();
                $queue->resetReportState($job['user'],$job['bot'],$chat,$job['id']);
                $state=null;
            }
            $journal->event('plan',$result['plan_route'] ?? (isset($result['report_state'])?'php_plan':'no_report_plan'),$startedJob);
            if (isset($result['plan_action'])) { $journal->event('plan_action',$result['plan_action'],$startedJob); }
            $kind=$result['context_kind'] ?? 'report';
            if (isset($result['report_state']) && in_array($kind,['clarification','report'],true)) {
                $guard();
                $plan=$result['report_state'];
                $plan['origin_message']=$state['origin_message'] ?? $job['id'];
                $contextToSave=[$job['user'],$job['bot'],$chat,$job['id'],$plan,$kind,$cfg['context'][$kind] ?? Config::CONTEXT_TTL];
            }
            if ($result['attachment'] !== null) {
                $excelStart=hrtime(true);
                try {
                    $contents = Excel::create($result['attachment']);
                    $journal->event('xlsx','ok',$excelStart);
                } catch (Throwable) {
                    $journal->event('xlsx','xlsx_failed',$excelStart);
                    $result['text'] .= "\nНе удалось сформировать Excel. Проверьте настройки экспорта.";
                }
            }
            }
            if ($contents!==null && !Bot::fileDeliveryAvailable()) {
                $contents=null;
                $result['text'].="\nФайл сформирован, но доставка через Битрикс24 недоступна.";
                $journal->event('delivery','disk_unavailable',$startedJob);
            }
            $guard();
        } catch (DomainException) {
            $journal->event('request','access_denied',$startedJob);
            $queue->transition($job,'cancelled'); continue;
        } catch (UpstreamError $error) {
            $result=['text'=>$error->getMessage(),'attachment'=>null];
            $contents=null;
            if ($chat!==null) {
                $contextToSave=null;
                $contextToInvalidate=[$job['user'],$job['bot'],$chat,$job['id']];
            }
        } catch (Throwable) {
            $journal->event('request','request_failed',$startedJob);
            if ($job['attempts'] < 2) { $queue->transition($job,'pending'); sleep(2); continue; }
            // Сообщить разрешённому пользователю об ошибке, не раскрывая подробности ответа внешнего сервиса.
            try {
                $message = Bot::message($job,Config::load());
                $result = ['text'=>'Не удалось обработать запрос. Проверьте подключение к AI и 1С или повторите запрос позже.','attachment'=>null];
                $contents = null; $guard = null;
                if ($chat!==null) {
                    $contextToSave=null;
                    $contextToInvalidate=[$job['user'],$job['bot'],$chat,$job['id']];
                }
            } catch (Throwable) { $queue->transition($job,'failed'); continue; }
        }
        try {
            // Повторно проверить права перед доставкой и сначала зафиксировать намерение отправки.
            if ($guard !== null) { $guard(); }
            $message = Bot::message($job,Config::load());
        } catch (Throwable) { $queue->transition($job,'cancelled'); continue; }
        $job = $queue->transition($job,'sending');
        $deliveryStart=hrtime(true);
        try {
            if ($contents !== null) { Bot::sendFile($job,$message,$result['text'],$contents); }
            else { Bot::send($job,$result['text']); }
            $journal->event('delivery','ok',$deliveryStart);
            $queue->transition($job,'done');
            if ($contextToInvalidate!==null) {
                try { $queue->resetReportState(...$contextToInvalidate); }
                catch (Throwable) { $journal->event('dialogue','save_failed',$startedJob); }
            }
            if ($contextToSave!==null) {
                try {
                    $queue->saveReportState(...$contextToSave);
                    $journal->event('dialogue_save','ok',$startedJob);
                }
                catch (Throwable) {
                    $journal->event('dialogue','save_failed',$startedJob);
                    // При ошибке сохранения нового результата удалить прежний контекст;
                    // иначе следующая выгрузка может использовать устаревшие отборы.
                    try { $queue->resetReportState(...array_slice($contextToSave,0,4)); }
                    catch (Throwable) { $journal->event('dialogue','save_failed',$startedJob); }
                }
            }
        } catch (Throwable) {
            $queue->transition($job,'uncertain');
            $journal->event('delivery','delivery_uncertain',$deliveryStart);
        } finally {
            // Уведомить открытый чат после попытки отправки IM независимо от состояния очереди.
            // Ошибка Pull не должна приводить к повторной отправке сообщения или вложения.
            Bot::flushPull();
            $journal->event('processing','finished',$startedJob);
        }
        if (($argv[2] ?? '') === '--once') { break; }
    }
} finally { fclose($lock); }

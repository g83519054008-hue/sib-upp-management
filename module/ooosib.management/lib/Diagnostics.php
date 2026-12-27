<?php
declare(strict_types=1);
namespace Sib\Management;

final class Diagnostics
{
    public static function command(string $text): ?string
    {
        $text=mb_strtolower(trim($text," \t\r\n.!?"));
        return match ($text) {
            '/help','help','/помощь','/справка','помощь','справка'=>'help',
            '/status','status','/статус','статус','статус бота','покажи статус'=>'status',
            '/check','check','/проверка','/проверить','проверка','диагностика','проверить соединение','проверь соединение'=>'check',
            '/reset','reset','/сброс','сброс','/сбросить','сбросить','сбросить контекст','сбрось контекст','очисти контекст'=>'reset',
            default=>str_starts_with($text,'/')?'unknown':null,
        };
    }

    private static function duration(int $seconds): string
    {
        $minutes=intdiv($seconds,60);
        $remainder=$seconds%60;
        return implode(' ',array_filter([$minutes>0?$minutes.' мин.':'',$remainder>0?$remainder.' сек.':'']));
    }

    private static function help(bool $admin,array $context): string
    {
        $report=self::duration($context['report']??Config::CONTEXT_TTL);
        $clarification=self::duration($context['clarification']??Config::CONTEXT_TTL);
        return "Справка — SIB Управленческий помощник\n\n"
            ."Задавайте вопросы обычным русским языком: о продажах, закупках, платежах, остатках, взаиморасчётах, документах и проектах 1С. Бот читает данные, но не изменяет их.\n\n"
            ."Команды (можно писать по-русски, без /):\n"
            ."• /help — помощь, справка: эта инструкция.\n"
            ."• /status — статус: проверить, отвечает ли бот.\n"
            ."• /reset — сброс: начать новый запрос без предыдущего контекста. Переписка останется.\n"
            .($admin?"• /check — проверка: диагностика компонентов и тестовый Excel (только для администратора).\n":"")
            ."\nКак задавать вопросы\n"
            ."• Укажите, что хотите узнать. При необходимости добавьте период, организацию, проект, контрагента, склад или детализацию.\n"
            ."• Если в новом запросе о движениях или оборотах нет периода, бот берёт всё доступное время и показывает разбивку по годам. Остатки и задолженность без даты — на сегодня.\n"
            ."• В новом отчёте, если организация не указана и такой отбор применим, бот берёт все доступные организации, показывает каждую отдельно и общий итог сопоставимых сумм.\n"
            ."• В продолжении диалога сохраняются прежние параметры. Новые явно указанные параметры заменяют старые. Для независимого вопроса напишите «сброс».\n"
            ."• Автоматический сброс: контекст отчёта перестаёт действовать через {$report} после последнего сохранённого отчёта. На ответ на уточняющий вопрос отводится {$clarification} Переписка не удаляется.\n"
            ."• «Сколько потрачено на проект» — исходящие платежи; «сколько куплено материалов» — закупки; «сколько заработали» — продажи, а не прибыль. Для прибыли нужны данные о выручке и фактических расходах.\n\n"
            ."Пример диалога\n"
            ."1. «Покажи директорскую сводку за ноябрь 2026 года по организации Альфа». Бот формирует сводку по выбранному периоду и организации.\n"
            ."2. «Расшифруй поступления по статьям ДДС». Бот детализирует поступления, сохраняя период и организацию.\n"
            ."3. «А теперь за октябрь». Меняется только период.\n"
            ."4. «Выгрузи в Excel». Бот формирует файл по последнему отчёту.\n"
            ."5. «Сброс». Можно начать независимый запрос.\n\n"
            ."Другие примеры: «Покажи закупки по проекту Строительство склада в разрезе групп номенклатуры», «Покажи ОСВ по счёту 60.01 с отбором по контрагенту», «Сравни продажи за 2025 и 2026 годы».\n\n"
            ."Если данных или подтверждённой методики недостаточно, бот сообщит об ограничении. Пустая выборка не всегда означает нулевой итог. Если ответ неполный, используйте более узкий период или отбор. При проблемах с доступом обращайтесь в обслуживающую организацию.";
    }

    public static function answer(string $command,bool $admin,array $checks,Journal $journal,array $context=[]): array
    {
        $result=['text'=>'Команда недоступна.','attachment'=>null];
        if ($command==='help' || $command==='unknown') {
            $result['text']=($command==='unknown'?"Команда не распознана.\n\n":'').self::help($admin,$context);
            return $result;
        }
        if ($command==='check' && !$admin) {
            $result['text']='Расширенная проверка доступна только администраторам модуля.';
            return $result;
        }
        $lines = $command==='status' ? ['Обработчик отвечает.'] : ['Проверка компонентов'];
        $labels=['version'=>'Модуль','portal'=>'Битрикс24','worker'=>'Worker и очередь','ai'=>'AI API и модель',
            'odata'=>'1С OData','sources'=>'Метаданные и инструменты','xlsx'=>'Excel','disk'=>'Доставка файлов'];
        $failedOData=false;
        foreach ($checks as $stage=>$check) {
            if ($command==='status' && $stage!=='version' && ($stage!=='worker' || !$admin)) { continue; }
            if ($command==='check' && $failedOData && $stage==='sources') {
                $lines[]='Метаданные и инструменты: проверка пропущена после ошибки доступа к 1С.';
                continue;
            }
            $start=hrtime(true);
            try {
                $data=$check();
                $health=is_array($data) ? $data['text'] : $data;
                $lines[]=$labels[$stage].': '.$health.'.';
                $journal->event($stage,is_array($data)?($data['code']??'ok'):'ok',$start);
                if ($stage==='xlsx' && is_array($data)) { $result['bytes']=$data['bytes']; }
                if ($stage==='disk' && $health!=='готова к проверочной доставке') { unset($result['bytes']); }
                if ($stage==='odata' && is_array($data) && ($data['code'] ?? 'ok')!=='ok') { $failedOData=true; }
            } catch (\Throwable $error) {
                $code=$error instanceof UpstreamError?$error->reason:'error';
                $message=$error instanceof UpstreamError?$error->getMessage():'проверка завершилась ошибкой';
                $lines[]=$labels[$stage].': '.rtrim($message,'.').'.';
                $journal->event($stage,$code,$start);
                if ($stage==='odata') { $failedOData=true; }
                if ($stage==='disk') { unset($result['bytes']); }
            }
        }
        if (isset($result['bytes'])) { $lines[]='Тестовый XLSX проверяет фактическую доставку в этот личный чат.'; }
        if ($admin) { $lines[]='ID проверки: '.$journal->requestId; }
        $result['text']=implode("\n",$lines);
        return $result;
    }

    public static function probes(array $cfg,Queue $queue,Transport $ai,Transport $odata,string $version,int $workerStarted): array
    {
        // Diagnose the same dynamic metadata path used by the analytical worker.
        // Do not probe a legacy list of report aliases with artificial periods.
        $reader=null;
        $getReader=static function()use(&$reader,$odata,$cfg):McpReader {
            return $reader??=new McpReader($odata,$cfg['odata']??[]);
        };
        return [
            'version'=>static fn()=> 'версия '.(preg_match('/^\d+\.\d+\.\d+$/D',$version)?$version:'не определена')
                .', запуск worker '.date('Y-m-d H:i:s P',$workerStarted),
            'portal'=>static function () use ($cfg): string {
                if (($cfg['bitrix']['base_url'] ?? '')==='') { return 'адрес портала не настроен'; }
                $curl=curl_init(Config::url($cfg['bitrix']['base_url']).'/');
                curl_setopt_array($curl,[CURLOPT_NOBODY=>true,CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,
                    CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
                    CURLOPT_CONNECTTIMEOUT=>3,CURLOPT_TIMEOUT=>4]);
                try {
                    $ok=curl_exec($curl);
                    $status=(int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE);
                    if ($ok===false || $status<200 || $status>=400) { throw new \RuntimeException('Portal health check failed'); }
                } finally { curl_close($curl); }
                return 'HTTPS отвечает';
            },
            'worker'=>static function () use ($queue): array {
                $counts=$queue->diagnosticCounts();
                return ['text'=>'работает, ожидают '.$counts['pending'].', выполняются '.$counts['running']
                    .', отправляются '.$counts['sending'].', с неопределённой доставкой '.$counts['uncertain']
                    .', повреждённых '.$counts['invalid'],'code'=>$counts['invalid']>0?'queue_invalid':'ok'];
            },
            'ai'=>static function () use ($cfg,$ai): array|string {
                $settings=$cfg['ai'] ?? [];
                if (($settings['allow_data_to_ai'] ?? false)!==true) { return ['text'=>'проверка отключена настройками','code'=>'disabled']; }
                if (($settings['base_url'] ?? '')==='' || ($settings['api_key'] ?? '')==='' || ($settings['model'] ?? '')==='') {
                    return ['text'=>'не заполнена конфигурация AI','code'=>'not_configured'];
                }
                $body=['model'=>$settings['model'],'messages'=>[['role'=>'user','content'=>'Reply only OK. This is a health check.']],
                    'stream'=>false,'max_tokens'=>32];
                $response=$ai->json('POST',Config::url($settings['base_url']).'/chat/completions',
                    ['Authorization: Bearer '.$settings['api_key'],'Content-Type: application/json'],$body);
                if (!is_array($response['choices'][0]['message'] ?? null)) { throw new UpstreamError('response','AI API'); }
                return 'запрос к настроенной модели выполнен';
            },
            'odata'=>static function () use ($cfg,$getReader): array|string {
                $settings=$cfg['odata'] ?? [];
                if (($settings['base_url'] ?? '')==='' || ($settings['username'] ?? '')==='' || ($settings['password'] ?? '')==='') {
                    return ['text'=>'не заполнено подключение к 1С','code'=>'not_configured'];
                }
                $client=$getReader();
                $schema=$client->metadata(true); // Fresh live GET, not a cached index.
                $entities=$schema['entities'];
                // Use organizations if published, otherwise a real published catalog.
                // Only a reference key, never business fields or user data in the result.
                $control=null;
                foreach (array_unique(['Catalog_Организации',...array_keys($entities)]) as $name) {
                    $e=$entities[$name]??null;
                    if (($e['class']??null)==='catalog' && ($e['properties']['Ref_Key']['type']??null)==='Edm.Guid'
                        && !isset($e['properties']['LineNumber'])) { $control=$name; break; }
                }
                if ($control===null) { return ['text'=>'метаданные получены, нет опубликованного справочника для контрольного GET','code'=>'no_control_source']; }
                $obj=$client->get($control,['select'=>['Ref_Key'],'top'=>1]);
                $rows=$obj['value']??$obj['d']['results']??null;
                if (!is_array($rows)||!array_is_list($rows)||count($rows)>1
                    || ($rows!==[] && (!is_array($rows[0])||!Report::isGuid($rows[0]['Ref_Key']??null)))) throw new UpstreamError('response','1С');
                return 'метаданные получены, авторизация и контрольный GET выполнены';
            },
            'sources'=>static function () use ($getReader,$cfg): array {
                $client=$getReader();
                $schema=$client->metadata();
                $definitions=(new McpToolAdapter($client))->definitions();
                $readTools=count(array_filter(array_keys($definitions),static fn($name)=>str_starts_with($name,'read_')||$name==='upp_read_virtual'));
                $legacyConfigured=!empty($cfg['odata']['virtual_sources']);
                $text=count($schema['entities']).' объектов опубликовано в OData; '.$readTools.' инструментов чтения зарегистрировано';
                $text.=$legacyConfigured
                    ? '; профиль сверенных методик УПП подключён ('.count(McpUppVerified::definitions()).' инструмента)'
                    : '; профиль сверенных методик УПП не подключён, универсальное чтение доступно';
                $text.='; проверены метаданные и контрольный GET, не каждый объект и не расчёты';
                return ['text'=>$text,'code'=>'ok'];
            },
            'xlsx'=>static function (): array {
                $data=Excel::create(['source'=>'synthetic','rows'=>[['Value'=>'12.50']], 'number_fields'=>['Value'],
                    'filters'=>[],'skip'=>0,'row_count'=>1,'partial'=>false]);
                $temp=tempnam(Queue::DIR,'diagnostic-');
                if ($temp===false) { throw new \RuntimeException('Workbook unavailable'); }
                try {
                    chmod($temp,0600);
                    if (file_put_contents($temp,$data)!==strlen($data)) { throw new \RuntimeException('Workbook unavailable'); }
                    $book=\PhpOffice\PhpSpreadsheet\IOFactory::createReader('Xlsx')->load($temp);
                    $valid=$book->getSheetNames()===['Отчёт'] && (float)$book->getActiveSheet()->getCell('A7')->getValue()===12.5;
                    $book->disconnectWorksheets();
                    if (!$valid) { throw new \RuntimeException('Workbook unavailable'); }
                } finally { unlink($temp); }
                return ['text'=>'тестовая книга прочитана после записи','bytes'=>$data];
            },
            'disk'=>static fn()=>Bot::fileDeliveryAvailable() ? 'готова к проверочной доставке' : 'DISK или FileService недоступен',
        ];
    }
}

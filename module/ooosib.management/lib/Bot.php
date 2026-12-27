<?php
declare(strict_types=1);
namespace Sib\Management;

use Bitrix\Main\Config\Option;
use Bitrix\Im\Bot as ImBot;
use Bitrix\Im\V2\Message;
use Bitrix\Im\V2\MessageCollection;
use Bitrix\Im\V2\Chat\PrivateChat;

final class Bot
{
    public static function id(): int { return (int)Option::get(Config::MODULE,'bot_id','0'); }
    public static function registration(): int
    {
        $id = (int)ImBot::register([
            'CODE'=>Config::CODE,'TYPE'=>ImBot::TYPE_BOT,'INSTALL_TYPE'=>ImBot::INSTALL_TYPE_SILENT,
            'MODULE_ID'=>Config::MODULE,'CLASS'=>self::class,'METHOD_MESSAGE_ADD'=>'onMessageAdd',
            'METHOD_BOT_DELETE'=>'onDelete','HIDDEN'=>'N','OPENLINE'=>'N',
            'TEXT_PRIVATE_WELCOME_MESSAGE'=>'Здравствуйте! Задайте вопрос о данных 1С УПП. Напишите «помощь» или /help, чтобы узнать команды и примеры запросов.',
            'PROPERTIES'=>['NAME'=>'SIB Управленческий помощник','WORK_POSITION'=>'1С УПП 1.3'],
        ]);
        if ($id < 1) { throw new \RuntimeException('Native bot registration failed'); }
        Option::set(Config::MODULE,'bot_id',(string)$id);
        return $id;
    }
    public static function onDelete($botId): bool
    {
        if ((int)$botId === self::id()) { Option::set(Config::MODULE,'bot_id','0'); }
        return true;
    }

    public static function onMessageAdd($messageId, array $fields): bool
    {
        try {
            $id = self::id();
            $user = (int)($fields['FROM_USER_ID'] ?? 0);
            if ($id < 1 || $user < 1 || (int)($fields['BOT_ID'] ?? 0) !== $id ||
                (int)($fields['TO_USER_ID'] ?? 0) !== $id ||
                ($fields['MESSAGE_TYPE'] ?? null) !== IM_MESSAGE_PRIVATE ||
                (string)($fields['DIALOG_ID'] ?? '') !== (string)$user || $user === $id ||
                ($fields['SYSTEM'] ?? 'N') === 'Y' || (int)$messageId < 1) { return true; }
            $cfg = Config::load();
            // Ignore attachments-only messages: current version works on text, not uploaded files.
            $text = trim((string)($fields['MESSAGE'] ?? ''));
            if ($text === '') { return true; }
            if (!in_array($user,$cfg['allowed_users'] ?? [],true)) {
                // Deny before enqueueing or evaluating any AI/1C request. Only
                // a verified, active human in this bot's actual private chat
                // receives a fixed, non-sensitive message.
                if (self::active($user)) {
                    $job=['id'=>(int)$messageId,'user'=>$user,'bot'=>$id];
                    try { self::privateMessage($job); }
                    catch (\DomainException) { return true; }
                    self::send($job,'У вас нет доступа к управленческому помощнику. Для получения доступа обратитесь в обслуживающую организацию.');
                }
                return true;
            }
            if (mb_strlen($text) > 4000 || !self::accepts($cfg,$user,$text)) { return true; }
            (new Queue())->enqueue((int)$messageId,$user,$id);
        } catch (\Throwable) {
            // Callback must not crash or delay sending a regular IM message.
            error_log('ooosib.management: unable to process a bot message');
        }
        return true;
    }

    public static function allowed(array $cfg, int $user): bool
    {
        return Config::allowed($cfg,$user) && self::active($user);
    }

    private static function active(int $user): bool
    {
        $row = \CUser::GetByID($user)->Fetch();
        return is_array($row) && ($row['ACTIVE'] ?? '') === 'Y' && ($row['EXTERNAL_AUTH_ID'] ?? '') !== 'bot';
    }

    private static function accepts(array $cfg,int $user,string $text): bool
    {
        return self::allowed($cfg,$user) || ($user>0 && ($cfg['diagnostics_enabled'] ?? false)
            && in_array($user,$cfg['allowed_users'] ?? [],true) && Diagnostics::command($text)!==null && self::active($user));
    }

    public static function diagnosticAdmin(array $cfg,int $user): bool
    {
        if (!in_array($user,$cfg['allowed_users'] ?? [],true)) { return false; }
        if (is_array($cfg['diagnostic_admins'] ?? null)) { return in_array($user,$cfg['diagnostic_admins'],true); }
        return in_array(1,array_map('intval',\CUser::GetUserGroup($user)),true);
    }

    /** Re-validate identity and the real conversation; never trust a queued chat ID. */
    public static function message(array $job, array $cfg): Message
    {
        $bot = (int)$job['bot']; $user = (int)$job['user'];
        if ($bot < 1 || $bot !== self::id() || !in_array($user,$cfg['allowed_users'] ?? [],true)) { throw new \DomainException('Access denied'); }
        $m = self::privateMessage($job);
        $text = trim((string)$m->getMessage());
        if ($text === '' || mb_strlen($text) > 4000 || !self::accepts($cfg,$user,$text)) {
            throw new \DomainException('Message or access is invalid');
        }
        return $m;
    }

    /** Verify the actual author, registration and private chat for a local reply. */
    private static function privateMessage(array $job): Message
    {
        $bot = (int)$job['bot']; $user = (int)$job['user'];
        if ($bot < 1 || $user < 1 || $user === $bot || $bot !== self::id()) { throw new \DomainException('Bot identity mismatch'); }
        $registration = ImBot::getCache($bot);
        if (($registration['MODULE_ID'] ?? '') !== Config::MODULE || ($registration['CODE'] ?? '') !== Config::CODE) {
            throw new \DomainException('Bot identity mismatch');
        }
        $m = new Message((int)$job['id']);
        if (!$m->getId() || $m->getAuthorId() !== $user || $m->isSystem() ||
            !$m->checkAccess($user)->isSuccess()) { throw new \DomainException('Message access denied'); }
        $chat = $m->getChat();
        if (!$chat instanceof PrivateChat || $chat->getCompanionId($user) !== $bot ||
            $chat->getCompanionId($bot) !== $user) { throw new \DomainException('Private chat mismatch'); }
        return $m;
    }

    public static function history(Message $current, int $user, int $bot): array
    {
        $rows = MessageCollection::find([
            'CHAT_ID'=>$current->getChatId(), 'LAST_ID'=>$current->getId(), 'WITHOUT_SYSTEM_MESSAGE'=>true
        ], ['ID'=>'DESC'], 8);
        $history = [];
        foreach ($rows as $m) {
            if (!$m instanceof Message || $m->getChatId() !== $current->getChatId() ||
                !$m->getId() || $m->getId() >= $current->getId() || $m->isSystem() ||
                !$m->checkAccess($user)->isSuccess() || !in_array($m->getAuthorId(),[$user,$bot],true)) { continue; }
            $text = trim((string)$m->getMessage());
            if ($text !== '') { $history[] = ['role'=>$m->getAuthorId()===$user?'user':'assistant','content'=>mb_substr($text,0,1200)]; }
        }
        $history = array_reverse($history);
        $history[] = ['role'=>'user','content'=>trim((string)$current->getMessage())];
        return $history;
    }

    public static function typing(array $job): void
    {
        try {
            ImBot::startWriting(['BOT_ID'=>$job['bot'],'MODULE_ID'=>Config::MODULE],(string)$job['user']);
        } catch (\Throwable) {
            error_log('ooosib.management: unable to send typing indicator');
        }
        self::flushPull();
    }

    /** Publish events from this CLI process independently of message persistence. */
    public static function flushPull(): void
    {
        try {
            if (!\Bitrix\Main\Loader::includeModule('pull')) { return; }
            $warned = false;
            // Pull warnings can include endpoint details. Record only the outcome.
            set_error_handler(static function () use (&$warned): bool {
                $warned = true;
                return true;
            }, E_WARNING | E_USER_WARNING);
            try {
                $sent = \Bitrix\Pull\Event::send();
            } finally {
                restore_error_handler();
            }
            if ($warned || $sent === false) {
                error_log('ooosib.management: Push & Pull reported a transport error');
            }
        } catch (\Throwable) {
            error_log('ooosib.management: Push & Pull flush failed');
        }
    }

    /** Parse only pipe-delimited Markdown table lines; escaped pipes remain cell content. */
    private static function tableCells(string $line): ?array
    {
        $cells = preg_split('~(?<!\\\\)\|~u', trim($line));
        if ($cells === false || count($cells) < 2) { return null; }
        if ($cells[0] === '') { array_shift($cells); }
        if (end($cells) === '') { array_pop($cells); }
        if (count($cells) < 2) { return null; }
        return array_map(static fn(string $cell): string => trim(str_replace('\\|','|',$cell)), $cells);
    }

    /** Format tables as mobile-readable lists, not executable Bitrix markup. */
    private static function plainTables(string $text): string
    {
        $lines = preg_split('/\r\n|\n|\r/', $text);
        if ($lines === false) { return $text; }
        $out = []; $fence = null; $count = count($lines);
        $cellText = static fn(string $cell): string => preg_replace('/\*\*([^*\r\n]+)\*\*/u','$1',$cell) ?? $cell;
        for ($i = 0; $i < $count; $i++) {
            $line = $lines[$i];
            if (preg_match('/^\s*([`~])\1{2,}/', $line, $match)) {
                if ($fence === null) { $fence = $match[1]; }
                elseif ($fence === $match[1]) { $fence = null; }
                $out[] = $line; continue;
            }
            if ($fence !== null || $i + 2 >= $count) { $out[] = $line; continue; }
            $header = self::tableCells($line);
            $divider = self::tableCells($lines[$i+1]);
            if ($header === null || $divider === null || count($header) !== count($divider)
                || array_filter($divider, static fn(string $cell): bool => preg_match('/^:?-{3,}:?$/D',$cell) !== 1)) {
                $out[] = $line; continue;
            }
            $rows = []; $j = $i + 2;
            while ($j < $count) {
                $row = self::tableCells($lines[$j]);
                if ($row === null || count($row) !== count($header)) { break; }
                $rows[] = array_map($cellText,$row); $j++;
            }
            if ($rows === []) { $out[] = $line; continue; }
            $header = array_map($cellText,$header);
            if (count($header) === 2) {
                // Keep both column labels (including units), then every original value.
                $out[] = implode(' — ',$header);
                foreach ($rows as $row) { $out[] = '• '.$row[0].' — '.$row[1]; }
            } else {
                if ($header[0] !== '') { $out[] = $header[0]; }
                foreach ($rows as $row) {
                    $parts = [];
                    for ($k = 1; $k < count($header); $k++) {
                        $parts[] = ($header[$k] !== '' ? $header[$k].': ' : '').$row[$k];
                    }
                    $out[] = '• '.$row[0].' — '.implode('; ',$parts);
                }
            }
            $i = $j - 1;
        }
        return implode("\n",$out);
    }

    /** Keep generated output inert in Bitrix's BBCode renderer. */
    public static function plain(string $text): string
    {
        $s = str_replace(['[',']','<','>'],['［','］','‹','›'], self::plainTables($text));
        return preg_replace('~https?://~i','https…//',$s) ?? $s;
    }
    public static function send(array $job, string $text): int
    {
        $id = ImBot::addMessage(['BOT_ID'=>$job['bot'],'MODULE_ID'=>Config::MODULE],[
            'DIALOG_ID'=>(string)$job['user'],'MESSAGE'=>self::plain($text),'URL_PREVIEW'=>'N',
        ]);
        if (!$id) { throw new \RuntimeException('Native IM send not confirmed'); }
        return (int)$id;
    }

    public static function sendFile(array $job, Message $current, string $text, string $contents): void
    {
        if (!self::fileDeliveryAvailable()) { throw new \RuntimeException('Disk unavailable'); }
        $result = (new \Bitrix\Im\V2\Service\FileService())->uploadFileToChat(
            $current->getChat(), 'UPP-' . $job['id'] . '.xlsx', base64_encode($contents), $job['bot'], self::plain($text)
        );
        if (!$result->isSuccess() || empty($result->getData()['messageId'])) {
            throw new \RuntimeException('File delivery not confirmed');
        }
    }

    public static function fileDeliveryAvailable(): bool
    {
        return \Bitrix\Main\Loader::includeModule('disk') &&
            method_exists(\Bitrix\Im\V2\Service\FileService::class,'uploadFileToChat');
    }
}

<?php
declare(strict_types=1);

namespace Bitrix\Main {
    final class Loader
    {
        public static bool $pullAvailable = true;
        public static function includeModule(string $name): bool { return $name === 'pull' && self::$pullAvailable; }
    }
}

namespace Bitrix\Im {
    final class Bot
    {
        public static array $calls = [];
        public static array $lastMessage = [];
        public static bool $failTyping = false;

        public static function startWriting(array $bot,string $dialog): bool
        {
            self::$calls[] = 'typing';
            if (self::$failTyping) { throw new \RuntimeException('Synthetic IM indicator error'); }
            return true;
        }

        public static function addMessage(array $bot,array $message): int
        {
            self::$calls[] = 'message';
            self::$lastMessage = $message;
            return 42;
        }
    }
}

namespace Bitrix\Pull {
    final class Event
    {
        public static string $mode = 'success';

        public static function send(): bool
        {
            \Bitrix\Im\Bot::$calls[] = 'flush';
            if (self::$mode === 'warning') { trigger_error('Synthetic private endpoint',E_USER_WARNING); }
            if (self::$mode === 'exception') { throw new \RuntimeException('Synthetic Pull transport exception'); }
            return self::$mode !== 'false';
        }
    }
}

namespace {
    use Bitrix\Im\Bot as ImStub;
    use Bitrix\Pull\Event;
    use Sib\Management\Bot;

    require_once __DIR__ . '/../module/ooosib.management/lib/Bot.php';
    $job = ['bot'=>99,'user'=>22];
    Bot::typing($job);
    check(ImStub::$calls === ['typing','flush'], 'typing flushes before the worker starts the report');
    ImStub::$calls = [];
    ImStub::$failTyping = true;
    Bot::typing($job);
    check(ImStub::$calls === ['typing','flush'], 'typing failure does not interrupt report processing');

    foreach (['warning','exception','false'] as $mode) {
        Event::$mode = $mode;
        ImStub::$calls = [];
        $previousHandlerCalls = 0;
        set_error_handler(static function () use (&$previousHandlerCalls): bool {
            $previousHandlerCalls++;
            return true;
        });
        try {
            $id = Bot::send($job,'Synthetic test reply');
            Bot::flushPull();
            check($id === 42 && ImStub::$calls === ['message','flush'] && $previousHandlerCalls === 0,
                'Pull '.$mode.' does not repeat the saved message or leak diagnostic details');
            trigger_error('Synthetic outer warning',E_USER_WARNING);
            check($previousHandlerCalls === 1, 'Pull '.$mode.' restores the previous error handler');
        } finally { restore_error_handler(); }
    }
    $summary = "Сводка\n\n| Показатель | Значение |\n|---|---:|\n| **Продажи** | 1 234,56 руб. |\n| Поток | −12,34 руб. |\n\nПериод подтверждён.";
    $expected = "Сводка\n\nПоказатель — Значение\n• Продажи — 1 234,56 руб.\n• Поток — −12,34 руб.\n\nПериод подтверждён.";
    check(Bot::plain($summary)===$expected,'Markdown two-column table is rendered as readable lines with signs and exact values');
    Bot::send($job,$summary);
    check(ImStub::$lastMessage['MESSAGE']===$expected,'Native chat delivery uses the presentation format');
    $compare = "Показатель | 2026, руб. | 2025, руб. | Изменение\n--- | ---: | ---: | ---:\nДоход | 100,00 | 125,00 | −20%";
    check(Bot::plain($compare)==="Показатель\n• Доход — 2026, руб.: 100,00; 2025, руб.: 125,00; Изменение: −20%",'Comparison table preserves all column meanings and values');
    $escaped="| Название | Значение |\n|---|---|\n| A \\| B | [B]<x>[/B] https://example.invalid |";
    check(Bot::plain($escaped)==="Название — Значение\n• A | B — ［B］‹x›［/B］ https…//example.invalid",'Escaped pipe and existing BBCode/URL protection preserved');
    $literal="Текст A | B\n\n```\n| A | B |\n|---|---|\n| 1 | 2 |\n```";
    check(Bot::plain($literal)===$literal,'Ordinary pipe text and fenced examples unchanged');

    ImStub::$calls = [];
    \Bitrix\Main\Loader::$pullAvailable = false;
    Bot::flushPull();
    check(ImStub::$calls === [], 'disabled Pull module does not block the worker');
}

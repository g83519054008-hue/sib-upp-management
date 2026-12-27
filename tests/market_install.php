<?php
declare(strict_types=1);
// Изолированные заглушки Bitrix API; настоящая установка проверяется на отдельной BitrixVM.
namespace Bitrix\Main {
    final class ModuleManager {
        public static bool $installed=false;
        public static bool $legacyInstalled=false;
        public static function isModuleInstalled(string $id): bool { return $id === 'sib.management' ? self::$legacyInstalled : self::$installed; }
        public static function registerModule(string $id): void { self::$installed=true; }
        public static function unRegisterModule(string $id): void { self::$installed=false; }
    }
    final class Loader {
        public static array $missing=[];
        public static function includeModule(string $id): bool { return !in_array($id,self::$missing,true); }
    }
}
namespace Bitrix\Main\Config {
    final class Option {
        public static int $deletes=0;
        public static function delete(string $module): void { self::$deletes++; }
    }
}
namespace Bitrix\Im {
    final class Bot {
        public static bool $allow=true;
        public static int $calls=0;
        public static function unRegister(array $args): bool { self::$calls++; return self::$allow; }
    }
}
namespace Sib\Management {
    final class Config {
        public const ENV_PATH=__DIR__.'/market_install_env_fixture';
        public const PATH=__DIR__.'/market_install_config_fixture';
        public static array $cfg=[];
        public static function load(): array { return self::$cfg; }
    }
    final class Bot {
        public static int $id=0;
        public static int $calls=0;
        public static bool $allow=true;
        public static function id(): int { return self::$id; }
        public static function registration(): int {
            self::$calls++;
            if (!self::$allow) { throw new \RuntimeException('synthetic registration failure'); }
            return self::$id=99;
        }
    }
    final class Queue {
        public const DIR=__DIR__.'/market_install_queue_fixture';
        public static bool $active=false;
        public function lock(string $name,bool $nonblocking) { return self::$active ? false : fopen('php://temp','w+'); }
    }
}
namespace {
    use Bitrix\Main\{ModuleManager, Loader};
    use Bitrix\Main\Config\Option;
    use Sib\Management\{Bot, Config, Queue};
    class CModule {}
    define('B_PROLOG_INCLUDED', true);
    $modulePath=$argv[1]??__DIR__.'/../module/ooosib.management';
    require $modulePath.'/install/index.php';
    function expect(bool $ok,string $label): void {
        if (!$ok) { throw new RuntimeException('FAIL '.$label); }
        echo 'PASS '.$label."\n";
    }
    function rejected(callable $fn): bool {
        try { $fn(); return false; } catch (RuntimeException) { return true; }
    }
    $m=new ooosib_management();
    expect($m->MODULE_ID==='ooosib.management','Marketplace module ID');
    ModuleManager::$legacyInstalled=true;
    expect(rejected(fn()=>$m->DoInstall()) && !ModuleManager::$installed && Bot::$calls===0,'legacy module blocks parallel installation');
    ModuleManager::$legacyInstalled=false;
    expect($m->MODULE_VERSION==='0.3.6' && $m->PARTNER_URI==='https://sib74.ru','version and vendor URL');
    Loader::$missing=['disk'];
    expect(rejected(fn()=>$m->DoInstall()) && !ModuleManager::$installed && Bot::$calls===0,'missing IM/Disk fails before registration');
    Loader::$missing=[];
    $_SERVER['DOCUMENT_ROOT']=__DIR__;
    touch(Config::ENV_PATH);
    try {
        Config::$cfg=['bitrix'=>['document_root'=>dirname(__DIR__)]];
        expect(rejected(fn()=>$m->DoInstall()) && !ModuleManager::$installed && Bot::$calls===0,'another portal configuration prevents registration');
        Config::$cfg=['bitrix'=>['document_root'=>__DIR__]];
        expect($m->DoInstall() && ModuleManager::$installed,'same portal config allows installation');
        ModuleManager::$installed=false;
        Bot::$id=0;
    } finally { unlink(Config::ENV_PATH); }
    mkdir(Queue::DIR,0700);
    try {
        expect(rejected(fn()=>$m->DoInstall()) && !ModuleManager::$installed,'orphan queue prevents registration');
    } finally { rmdir(Queue::DIR); }
    Bot::$allow=false;
    expect(rejected(fn()=>$m->DoInstall()) && !ModuleManager::$installed,'failed bot registration rolls back new installation');
    Bot::$allow=true;
    expect($m->DoInstall() && ModuleManager::$installed && Bot::$id===99,'fresh install without configured AI/OData');
    $calls=Bot::$calls;
    expect($m->DoInstall() && Bot::$calls===$calls,'repeat install does not create duplicate bot');
    Bot::$id=0;
    expect($m->DoInstall() && Bot::$id===99 && Bot::$calls===$calls+1,'repair missing bot registration');
    if (!mkdir(Queue::DIR,0700)) { throw new RuntimeException('Cannot initialize test fixture'); }
    try {
        Queue::$active=true;
        expect(rejected(fn()=>$m->DoUninstall()) && ModuleManager::$installed && Option::$deletes===0 && \Bitrix\Im\Bot::$calls===0,'active worker blocks uninstall');
        Queue::$active=false;
        \Bitrix\Im\Bot::$allow=false;
        expect(rejected(fn()=>$m->DoUninstall()) && ModuleManager::$installed && Option::$deletes===0,'failed bot removal preserves installed module');
        \Bitrix\Im\Bot::$allow=true;
        expect($m->DoUninstall() && !ModuleManager::$installed && Option::$deletes===1 && is_dir(Queue::DIR),'uninstall deregisters without deleting queue');
    } finally { rmdir(Queue::DIR); }
}

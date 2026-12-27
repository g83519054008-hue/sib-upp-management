<?php
if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) { return; }
use Bitrix\Main\ModuleManager;
use Bitrix\Main\Loader;

class ooosib_management extends CModule
{
    public $MODULE_ID = 'ooosib.management';
    public $MODULE_VERSION;
    public $MODULE_VERSION_DATE;
    public $MODULE_NAME = 'SIB Управленческий помощник';
    public $MODULE_DESCRIPTION = 'Личный AI-бот руководителя и отчёты 1С УПП по запросу';
    public $PARTNER_NAME;
    public $PARTNER_URI;

    public function __construct()
    {
        $this->PARTNER_NAME = "SIB";
        $this->PARTNER_URI = "https://sib74.ru";
        require __DIR__ . '/version.php';
        $this->MODULE_VERSION = $arModuleVersion['VERSION'];
        $this->MODULE_VERSION_DATE = $arModuleVersion['VERSION_DATE'];
    }

    private function preflight(): void
    {
        // Версия Маркета имеет отдельный идентификатор. Не устанавливать поверх ручной версии: общие каталоги и бот.
        if (ModuleManager::isModuleInstalled('sib.management')) {
            throw new DomainException('Уже установлен модуль sib.management. Для перехода на версию Маркета нужна отдельная миграция администратором.');
        }
        if (PHP_VERSION_ID < 80200 || PHP_INT_SIZE < 8) {
            throw new DomainException('Требуется PHP 8.2 или новее (64-разрядный).');
        }
        $extensions = ['curl','mbstring','bcmath','ctype','dom','fileinfo','filter','gd','iconv',
            'libxml','simplexml','xml','xmlreader','xmlwriter','zip','zlib','openssl'];
        $missing = array_filter($extensions, static fn($ext) => !extension_loaded($ext));
        if ($missing) {
            throw new DomainException('Не установлены расширения PHP: ' . implode(', ', $missing));
        }
        if (!is_file(dirname(__DIR__) . '/vendor/autoload.php')) {
            throw new DomainException('Нет библиотек Excel. Используйте полный установочный пакет или установите зависимости Composer по инструкции.');
        }
        if (!Loader::includeModule('im') || !Loader::includeModule('disk')) {
            throw new DomainException('Требуются модули IM и Disk коробочного Битрикс24.');
        }
        // Глобальные каталоги worker рассчитаны на один независимый портал.
        // Не регистрировать нового бота на втором портале с чужой конфигурацией.
        if (!class_exists(\Sib\Management\Config::class, false)) {
            require_once dirname(__DIR__) . '/lib/Config.php';
        }
        $cfgExists = false;
        foreach ([\Sib\Management\Config::ENV_PATH, \Sib\Management\Config::PATH] as $path) {
            if (file_exists($path) || is_link($path)) { $cfgExists = true; break; }
        }
        if ($cfgExists) {
            try {
                $cfg = \Sib\Management\Config::load();
            } catch (Throwable) {
                throw new DomainException('Существующая конфигурация недоступна. Проверьте её с администратором ОС.');
            }
            $configuredRoot = $cfg['bitrix']['document_root'] ?? '';
            $currentRoot = $_SERVER['DOCUMENT_ROOT'] ?? '';
            $configured = is_string($configuredRoot) && $configuredRoot !== '' ? realpath($configuredRoot) : false;
            $current = is_string($currentRoot) && $currentRoot !== '' ? realpath($currentRoot) : false;
            if (!$configured || !$current || $configured !== $current) {
                throw new DomainException('Существующая конфигурация относится к другому порталу или не содержит корень сайта.');
            }
        } elseif (self::hasExistingQueue()) {
            throw new DomainException('Найдена очередь без конфигурации. Проверьте прежнюю установку с администратором ОС.');
        }
    }

    private static function hasExistingQueue(): bool
    {
        if (!class_exists(\Sib\Management\Queue::class, false)) {
            require_once dirname(__DIR__) . '/lib/Queue.php';
        }
        $dir = \Sib\Management\Queue::DIR;
        return file_exists($dir) || is_link($dir);
    }

    private function failure(string $message, Throwable $cause): bool
    {
        if (PHP_SAPI === 'cli') { throw new RuntimeException($message, 0, $cause); }
        global $APPLICATION;
        // Не показываем исключения API, адреса, настройки и трассировку в административном интерфейсе.
        $APPLICATION->ThrowException($message);
        return false;
    }

    private function installModule(): void
    {
        $wasInstalled = ModuleManager::isModuleInstalled($this->MODULE_ID);
        ModuleManager::registerModule($this->MODULE_ID);
        try {
            if (!Loader::includeModule($this->MODULE_ID)) { throw new RuntimeException('Не удалось загрузить модуль'); }
            if (!$wasInstalled || !\Sib\Management\Bot::id()) {
                \Sib\Management\Bot::registration();
            }
        } catch (Throwable $e) {
            if (!$wasInstalled) { ModuleManager::unRegisterModule($this->MODULE_ID); }
            throw $e;
        }
    }

    public function DoInstall()
    {
        try {
            $this->preflight();
        } catch (DomainException $e) {
            return $this->failure($e->getMessage(), $e);
        } catch (Throwable $e) {
            return $this->failure('Не удалось проверить компоненты модуля.', $e);
        }
        try {
            $this->installModule();
        } catch (Throwable $e) {
            return $this->failure('Не удалось зарегистрировать модуль и чат-бота. Проверьте модули IM и Disk и повторите установку.', $e);
        }
        if (PHP_SAPI !== 'cli') {
            global $APPLICATION;
            $APPLICATION->IncludeAdminFile('SIB Управленческий помощник — установка', __DIR__ . '/step.php');
        }
        return true;
    }

    public function DoUninstall()
    {
        $lock = null;
        try {
            if (!Loader::includeModule('im') || !Loader::includeModule($this->MODULE_ID)) {
                throw new RuntimeException('Не удалось загрузить модуль');
            }
            // Фоновая служба останавливается администратором до удаления.
            // Не удалять бота во время активной обработки задания.
            $dir = \Sib\Management\Queue::DIR;
            if (file_exists($dir) || is_link($dir)) {
                $lock = (new \Sib\Management\Queue())->lock('worker', true);
                if (!$lock) {
                    throw new DomainException('Остановите и отключите службу sib-upp-management, затем повторите удаление.');
                }
            }
            $id = \Sib\Management\Bot::id();
            if ($id && !\Bitrix\Im\Bot::unRegister(['BOT_ID'=>$id,'MODULE_ID'=>$this->MODULE_ID])) {
                throw new RuntimeException('Не удалось удалить бота');
            }
            \Bitrix\Main\Config\Option::delete($this->MODULE_ID);
            ModuleManager::unRegisterModule($this->MODULE_ID);
            // Не удалять настройки, очередь и пользовательские данные автоматически.
        } catch (DomainException $e) {
            return $this->failure($e->getMessage(), $e);
        } catch (Throwable $e) {
            return $this->failure('Не удалось удалить модуль. Остановите службу sib-upp-management и проверьте её состояние и доступность IM.', $e);
        } finally {
            if (is_resource($lock)) { fclose($lock); }
        }
        if (PHP_SAPI !== 'cli') {
            global $APPLICATION;
            $APPLICATION->IncludeAdminFile('SIB Управленческий помощник — удаление', __DIR__ . '/unstep.php');
        }
        return true;
    }
}

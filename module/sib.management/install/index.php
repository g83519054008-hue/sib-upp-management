<?php
if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) { return; }
use Bitrix\Main\ModuleManager;
use Bitrix\Main\Loader;

class sib_management extends CModule
{
    public $MODULE_ID = 'sib.management';
    public $MODULE_VERSION;
    public $MODULE_VERSION_DATE;
    public $MODULE_NAME = 'SIB Управленческий помощник';
    public $MODULE_DESCRIPTION = 'Личный AI-бот руководителя и отчёты 1С УПП по запросу';
    public $PARTNER_NAME = 'SIB';
    public function __construct()
    {
        require __DIR__ . '/version.php';
        $this->MODULE_VERSION = $arModuleVersion['VERSION'];
        $this->MODULE_VERSION_DATE = $arModuleVersion['VERSION_DATE'];
    }
    public function DoInstall()
    {
        if (PHP_VERSION_ID < 80200 || !Loader::includeModule('im') || !Loader::includeModule('disk')) {
            throw new RuntimeException('Требуются PHP 8.2 или новее, модули IM и Disk');
        }
        $wasInstalled = ModuleManager::isModuleInstalled($this->MODULE_ID);
        ModuleManager::registerModule($this->MODULE_ID);
        try {
            if (!Loader::includeModule($this->MODULE_ID)) { throw new RuntimeException('Не удалось загрузить модуль'); }
            \Sib\Management\Bot::registration();
        } catch (Throwable $e) {
            if (!$wasInstalled) { ModuleManager::unRegisterModule($this->MODULE_ID); }
            throw $e;
        }
    }
    public function DoUninstall()
    {
        if (!Loader::includeModule('im') || !Loader::includeModule($this->MODULE_ID)) { throw new RuntimeException('Не удалось загрузить модуль'); }
        $id = \Sib\Management\Bot::id();
        if ($id && !\Bitrix\Im\Bot::unRegister(['BOT_ID'=>$id,'MODULE_ID'=>$this->MODULE_ID])) {
            throw new RuntimeException('Не удалось удалить бота; регистрация модуля сохранена');
        }
        \Bitrix\Main\Config\Option::delete($this->MODULE_ID);
        ModuleManager::unRegisterModule($this->MODULE_ID);
        // Сохранить внешнюю конфигурацию и очередь; удаление приватного состояния выполняет оператор явно.
    }
}

<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/bootstrap.php';
require dirname(__DIR__) . '/install/index.php';
$module = new ooosib_management();
if (($argv[2] ?? '') === '--uninstall') {
    $module->DoUninstall();
    echo "Модуль удалён. Внешняя конфигурация и каталог очереди сохранены.\n";
} else {
    $module->DoInstall();
    echo "Бот зарегистрирован: " . \Sib\Management\Bot::id() . "\n";
}

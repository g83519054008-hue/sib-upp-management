<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = realpath($argv[1] ?? '');
if (!$root || !is_file($root . '/bitrix/modules/main/include/prolog_before.php')) {
    fwrite(STDERR,"Использование: php SCRIPT /path/to/bitrix/document_root\n"); exit(2);
}
$_SERVER['DOCUMENT_ROOT'] = $root;
define('NO_KEEP_STATISTIC',true);
define('NOT_CHECK_PERMISSIONS',true); // Только запуск CLI; все проверки чата и пользователя при обработке задания сохраняются.
require $root . '/bitrix/modules/main/include/prolog_before.php';

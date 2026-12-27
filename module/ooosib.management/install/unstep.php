<?php
if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) { return; }
?>
<p>Модуль и бот сняты с регистрации. Конфигурация, очередь и файлы пользователей не удалены.</p>
<p>Убедитесь, что служба sib-upp-management остановлена и отключена. Остатки системной службы и приватных каталогов удаляет администратор отдельно после резервного копирования.</p>
<form action="partner_modules.php" method="get"><input type="hidden" name="lang" value="<?=htmlspecialcharsbx(LANGUAGE_ID)?>"><input type="submit" value="Вернуться к модулям"></form>

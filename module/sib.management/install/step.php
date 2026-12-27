<?php
if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) { return; }
?>
<p>Модуль зарегистрирован. Для новой установки аналитика ещё не настроена и не отправляет запросов в ИИ или 1С.</p>
<p>Администратору сервера: подготовьте службу и защищённую конфигурацию по инструкции «Установка через Маркет». Настройте учётную запись 1С только для чтения, собственный API ИИ, список пользователей и запустите службу после проверки настроек.</p>
<p>Если это существующая установка, её конфигурация не заменяется.</p>
<p><a href="https://github.com/g83519054008-hue/sib-upp-management/blob/main/docs/marketplace.md">Инструкция установки и удаления</a></p>
<form action="partner_modules.php" method="get"><input type="hidden" name="lang" value="<?=htmlspecialcharsbx(LANGUAGE_ID)?>"><input type="submit" value="Вернуться к модулям"></form>

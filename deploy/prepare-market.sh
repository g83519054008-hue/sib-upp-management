#!/usr/bin/env bash
# Выполнять только проверенную копию из релизного архива от администратора ОС.
# Не запускает службу, не выполняет запросы, не меняет существующую установку.
set -euo pipefail
umask 077
fail() { printf '%s\n' "$*" >&2; exit 1; }
usage() {
    printf '%s\n' 'Использование: bash prepare-market.sh --plan|--prepare DOCUMENT_ROOT USER PHP_BIN' \
        'Подготовка только новой установки (один независимый портал на сервере).' \
        'Пример: bash prepare-market.sh --prepare /home/bitrix/www bitrix /usr/bin/php'
}
[[ $# -eq 4 ]] || { usage; exit 2; }
mode=$1
[[ $mode == --plan || $mode == --prepare ]] || { usage; exit 2; }
root=$(realpath -e -- "$2") || fail 'Корень портала не найден.'
user=$3
php=$(realpath -e -- "$4") || fail 'PHP CLI не найден.'
[[ $root =~ ^/[A-Za-z0-9._/-]+$ && $php =~ ^/[A-Za-z0-9._/-]+$ && $user =~ ^[a-zA-Z_][a-zA-Z0-9_-]*$ ]] || fail 'Используйте обычные абсолютные пути Linux без пробелов.'
[[ -f "$root/bitrix/modules/main/include/prolog_before.php" && -x "$php" ]] || fail 'Не найдены Битрикс или PHP CLI.'
uid=$(id -u "$user") || fail 'Пользователь не найден.'
[[ $uid != 0 ]] || fail 'Обработчик не должен работать от root.'
group=$(id -gn "$user")
[[ $group =~ ^[a-zA-Z_][a-zA-Z0-9_-]*$ ]] || fail 'Недопустимое имя группы.'
modules=()
for candidate in "$root/bitrix/modules/ooosib.management" "$root/local/modules/ooosib.management"; do
    if [[ -f "$candidate/bin/worker.php" ]]; then modules+=("$candidate"); fi
done
[[ ${#modules[@]} -eq 1 ]] || fail 'Должна быть ровно одна установленная копия модуля.'
module=${modules[0]}
[[ -f "$module/vendor/autoload.php" ]] || fail 'В установленном модуле отсутствуют библиотеки Excel.'
# Скрипт использует неизменённые примеры из проверенного установочного архива.
here=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)
example="$here/../config/.env.example"
profile="$here/../config/upp13.sources.json"
[[ -f "$example" && -f "$profile" ]] || fail 'Нужен полный архив Маркета со штатными примерами.'
cfg=/etc/sib-upp-management
queue=/var/lib/sib-upp-management
unit=/etc/systemd/system/sib-upp-management.service
printf 'Портал: %s\nМодуль: %s\nПользователь: %s:%s\nPHP: %s\n' "$root" "$module" "$user" "$group" "$php"
printf 'Будут созданы: %s, %s, %s\n' "$cfg" "$queue" "$unit"
[[ $mode == --prepare ]] || exit 0
[[ $EUID -eq 0 ]] || fail 'Подготовку выполняет администратор ОС (root).'
command -v systemctl >/dev/null && command -v runuser >/dev/null || fail 'Нужны systemd и runuser.'
[[ -d /run/systemd/system ]] || fail 'systemd не запущен.'
# Один независимый портал на ОС. Не занимать каталоги существующего модуля
# (включая legacy-конфигурацию, пустые каталоги и ссылки), не менять работающую службу.
for path in "$cfg" "$queue" "$unit"; do
    [[ ! -e "$path" && ! -L "$path" ]] || fail 'Обнаружена прежняя установка. Используйте инструкцию обновления; ничего не изменено.'
done
if systemctl cat sib-upp-management.service >/dev/null 2>&1; then
    fail 'Служба уже существует. Ничего не изменено.'
fi
# Проверка PHP CLI с правами будущего обработчика, без загрузки кода портала от root.
runuser -u "$user" -- "$php" -r '
$ext=["curl","mbstring","bcmath","ctype","dom","fileinfo","filter","gd","iconv","libxml","simplexml","xml","xmlreader","xmlwriter","zip","zlib","openssl"];
if (PHP_SAPI!=="cli" || PHP_VERSION_ID<80200 || PHP_INT_SIZE<8) { exit(1); }
foreach ($ext as $e) { if (!extension_loaded($e)) { fwrite(STDERR,"PHP: ".$e."\n"); exit(1); } }
' || fail 'PHP CLI не соответствует требованиям.'
# mkdir без -p: не подменять уже существовавший каталог даже при повторном запуске.
mkdir -m 0750 -- "$cfg"
chown root:"$group" "$cfg"
mkdir -m 0700 -- "$queue"
chown "$user":"$group" "$queue"
# .env создаётся выключенным. Никогда не загружаем его как shell-скрипт.
sed -e 's/^SIB_ENABLED=.*/SIB_ENABLED=false/' -e "s|^BITRIX_DOCUMENT_ROOT=.*|BITRIX_DOCUMENT_ROOT=$root|" "$example" > "$cfg/.env"
chown root:"$group" "$cfg/.env"
chmod 0640 "$cfg/.env"
install -o root -g "$group" -m 0640 -- "$profile" "$cfg/upp13.sources.example.json"
# Не включать профиль автоматически: его необходимо проверить на собственной базе.
# Не запускаем systemd от имени веб-пользователя; создание юнита только по этому явному CLI-вызову.
(set -o noclobber; cat > "$unit" <<EOF
[Unit]
Description=SIB - обработчик управленческого помощника УПП
After=network.target

[Service]
Type=simple
User=$user
Group=$group
WorkingDirectory=$root
ExecStart=$php $module/bin/worker.php $root
Restart=always
RestartSec=3
TimeoutStopSec=30
UMask=0077
NoNewPrivileges=true
PrivateTmp=true

[Install]
WantedBy=multi-user.target
EOF
)
chmod 0644 "$unit"
systemctl daemon-reload
printf '%s\n' 'Подготовка завершена. Служба не запущена, аналитика отключена.' \
    'Заполните /etc/sib-upp-management/.env, проверьте настройки и только затем включите модуль и службу по инструкции.'

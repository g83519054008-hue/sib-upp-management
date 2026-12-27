#!/usr/bin/env bash
# Этот тест создаёт системные каталоги ТОЛЬКО на одноразовом GitHub-hosted runner.
set -euo pipefail
[[ ${GITHUB_ACTIONS:-} == true && ${RUNNER_ENVIRONMENT:-} == github-hosted ]] || {
    echo 'Тест предназначен только для одноразового GitHub-hosted runner.' >&2; exit 2;
}
archive=$(realpath "$1")
tmp=$(mktemp -d)
# Не трогать имеющуюся установку даже на тестовой машине.
for path in /etc/sib-upp-management /var/lib/sib-upp-management /etc/systemd/system/sib-upp-management.service; do
    [[ ! -e "$path" && ! -L "$path" ]] || { echo 'Системные пути уже заняты'; exit 2; }
done
trap 'sudo rm -rf -- "$tmp"' EXIT
unzip -q "$archive" -d "$tmp"
portal="$tmp/portal"
mkdir -p "$portal/bitrix/modules/main/include" "$portal/bitrix/modules"
touch "$portal/bitrix/modules/main/include/prolog_before.php"
cp -a "$tmp/.last_version" "$portal/bitrix/modules/ooosib.management"
script="$tmp/.last_version/deploy/prepare-market.sh"
sudo bash "$script" --prepare "$portal" "$(id -un)" "$(command -v php)"
sudo test -f /etc/sib-upp-management/.env
sudo grep -qx 'SIB_ENABLED=false' /etc/sib-upp-management/.env
sudo grep -qx 'AI_ALLOW_DATA_TO_AI=false' /etc/sib-upp-management/.env
[[ $(sudo stat -c '%a:%U' /etc/sib-upp-management/.env) == '640:root' ]]
[[ $(sudo stat -c '%a:%U' /var/lib/sib-upp-management) == "700:$(id -un)" ]]
sudo systemd-analyze verify /etc/systemd/system/sib-upp-management.service
if systemctl is-active --quiet sib-upp-management.service || systemctl is-enabled --quiet sib-upp-management.service; then
    echo 'Служба не должна запускаться или включаться при подготовке'; exit 1
fi
before=$(sudo sha256sum /etc/sib-upp-management/.env)
if sudo bash "$script" --prepare "$portal" "$(id -un)" "$(command -v php)"; then
    echo 'Повторная подготовка должна быть отклонена'; exit 1
fi
[[ "$before" == "$(sudo sha256sum /etc/sib-upp-management/.env)" ]]
echo 'PASS isolated Linux setup, permissions, valid systemd unit, service disabled, repeated setup leaves config unchanged'
# Runner одноразовый: системные каталоги останутся только до его уничтожения.

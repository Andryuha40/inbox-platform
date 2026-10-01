#!/usr/bin/env bash
# Скан вложений антивирусом. FreeScout сам вложения не проверяет.
#
#   sudo crontab -e
#   30 4 * * * <папка установки>/scripts/clamscan.sh >> /var/log/inbox-clamav.log 2>&1

set -euo pipefail
ALERT_TO="${ALERT_TO:-}"   # куда писать о находках; пусто — только в журнал

echo "[$(date '+%F %T')] старт скана"

# Сканируем том с вложениями, смонтированный в контейнер clamav как /scan (только чтение).
# --infected: в лог попадают только находки.
if docker exec ${CLAMAV_CONTAINER:-inbox-clamav} clamdscan --infected --multiscan --fdpass /scan; then
    echo "[$(date '+%F %T')] чисто"
else
    RC=$?
    if [[ ${RC} -eq 1 ]]; then
        echo "[$(date '+%F %T')] НАЙДЕНЫ ЗАРАЖЁННЫЕ ФАЙЛЫ"
        # Файлы намеренно НЕ удаляются автоматически: это вложение в реальной
        # переписке с клиентом, решение о судьбе письма принимает человек.
        docker exec ${CLAMAV_CONTAINER:-inbox-clamav} clamdscan --infected --multiscan --fdpass /scan || true
        # Письмо уходит, только если адрес задан и в системе есть чем отправить.
        if [[ -n "${ALERT_TO}" ]] && command -v mail >/dev/null; then
            echo "Антивирус нашёл заражённые вложения, подробности в журнале на сервере." \
                | mail -s "Обнаружены заражённые вложения" "${ALERT_TO}" || true
        fi
    else
        echo "[$(date '+%F %T')] ошибка сканера, код ${RC}"
    fi
fi

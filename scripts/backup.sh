#!/usr/bin/env bash
# Ежедневный бэкап FreeScout.
#
# Ключевая идея: сервер умеет только ЗАПИСЫВАТЬ бэкапы, но не читать их.
# Шифрование идёт публичным ключом age, приватный ключ на сервере не хранится
# вообще — он лежит у вас (менеджер паролей + бумажная копия в сейфе).
# Поэтому компрометация машины не даёт доступа к архиву переписки.
#
# Установка:
#   sudo apt install age
#   # на СВОЁЙ машине, не на сервере:
#   age-keygen -o backup-key.age      # приватный ключ — забрать себе
#   # публичную часть (строка age1...) положить на сервер:
#   echo 'age1xxxxxxxx...' > <папка установки>/backup-recipient.pub
#
#   sudo crontab -e
#   15 3 * * * <папка установки>/scripts/backup.sh >> /var/log/inbox-backup.log 2>&1

set -euo pipefail

STACK_DIR="${STACK_DIR:-/opt/inbox-platform}"
BACKUP_DIR="${STACK_DIR}/backups"
RECIPIENT_FILE="${STACK_DIR}/backup-recipient.pub"
KEEP_DAYS=14
STAMP="$(date +%Y-%m-%d_%H%M)"
WORK="$(mktemp -d)"

log()  { echo "[$(date '+%Y-%m-%d %H:%M:%S')] $*"; }
fail() { log "ОШИБКА: $*"; exit 1; }
cleanup() { rm -rf "${WORK}"; }
trap cleanup EXIT

[[ -f "${RECIPIENT_FILE}" ]] || fail "нет ${RECIPIENT_FILE} — публичный ключ age не установлен"
RECIPIENT="$(tr -d '[:space:]' < "${RECIPIENT_FILE}")"
mkdir -p "${BACKUP_DIR}"

cd "${STACK_DIR}"
# shellcheck disable=SC1091
set -a; source .env; set +a

# ── 1. Дамп БД ───────────────────────────────────────────────────────────
# --single-transaction: консистентный снимок InnoDB без блокировки таблиц,
# то есть сервис во время бэкапа продолжает работать.
log "дамп базы ${DB_NAME}"
docker exec ${DB_CONTAINER:-inbox-db} mariadb-dump \
    --single-transaction --quick --routines --triggers --events \
    -u root -p"${DB_ROOT_PASS}" "${DB_NAME}" > "${WORK}/db.sql" \
    || fail "mariadb-dump не отработал"

DB_SIZE=$(stat -c%s "${WORK}/db.sql")
[[ "${DB_SIZE}" -gt 10240 ]] || fail "дамп подозрительно мал (${DB_SIZE} байт) — проверить вручную"
log "дамп готов: $(numfmt --to=iec "${DB_SIZE}")"

# ── 2. Данные приложения: вложения, модули, конфиг ───────────────────────
log "архивирование ./data"
tar -C "${STACK_DIR}" -czf "${WORK}/data.tar.gz" data \
    || fail "не удалось упаковать data"

# ── 3. Один архив, зашифрованный публичным ключом ────────────────────────
log "шифрование"
tar -C "${WORK}" -cf - db.sql data.tar.gz \
    | age -r "${RECIPIENT}" -o "${BACKUP_DIR}/inbox-${STAMP}.tar.age" \
    || fail "age не отработал"

# ── 4. .env отдельно ─────────────────────────────────────────────────────
# Намеренно отдельным файлом: в нём APP_KEY, которым зашифрованы пароли
# от почтовых ящиков. Хранить его вместе с дампом БД означает сложить
# замок и ключ от него в один конверт. Этот файл вывозится на ДРУГОЕ
# хранилище, отличное от основного архива.
age -r "${RECIPIENT}" -o "${BACKUP_DIR}/env-${STAMP}.age" "${STACK_DIR}/.env" \
    || fail "не удалось зашифровать .env"

SIZE=$(stat -c%s "${BACKUP_DIR}/inbox-${STAMP}.tar.age")
log "бэкап готов: inbox-${STAMP}.tar.age ($(numfmt --to=iec "${SIZE}"))"

# ── 5. Вывоз копии за пределы машины ─────────────────────────────────────
# ОБЯЗАТЕЛЬНО настроить. Бэкап, лежащий на том же компьютере, не защищает
# ни от пожара, ни от кражи, ни от шифровальщика.
# Раскомментировать один из вариантов после настройки:
#
# rclone copy "${BACKUP_DIR}/inbox-${STAMP}.tar.age" remote:freescout/ || log "ПРЕДУПРЕЖДЕНИЕ: вывоз копии не удался"
# rsync -a "${BACKUP_DIR}/inbox-${STAMP}.tar.age" backup@другая-площадка:/backup/ || log "ПРЕДУПРЕЖДЕНИЕ: вывоз копии не удался"
log "ПРЕДУПРЕЖДЕНИЕ: вывоз копии за пределы машины не настроен — см. шаг 5 в этом скрипте"

# ── 6. Ротация ───────────────────────────────────────────────────────────
find "${BACKUP_DIR}" -name 'inbox-*.tar.age' -mtime "+${KEEP_DAYS}" -delete
find "${BACKUP_DIR}" -name 'env-*.age'           -mtime "+${KEEP_DAYS}" -delete
log "готово. в каталоге: $(find "${BACKUP_DIR}" -name 'inbox-*.tar.age' | wc -l) архивов"

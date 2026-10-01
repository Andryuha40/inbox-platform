#!/usr/bin/env bash
# Проверка восстановления из бэкапа. Запускать ЕЖЕМЕСЯЧНО.
#
# Бэкап, который ни разу не разворачивали, бэкапом не является: чаще всего
# выясняется, что дамп пустой, ключ потерян или в архиве нет вложений.
#
# Запускать на ОТДЕЛЬНОЙ машине или в отдельной VM, не на боевой.
# Нужен приватный ключ age — тот, который хранится у вас, а не на сервере.
#
# Использование:
#   ./restore-test.sh inbox-2026-10-01_0315.tar.age ~/backup-key.age

set -euo pipefail

ARCHIVE="${1:?укажите файл архива}"
KEYFILE="${2:?укажите приватный ключ age}"
WORK="$(mktemp -d)"
trap 'rm -rf "${WORK}"' EXIT

echo "== 1. Расшифровка"
age -d -i "${KEYFILE}" "${ARCHIVE}" | tar -C "${WORK}" -xf - 
[[ -f "${WORK}/db.sql" ]]      || { echo "ПРОВАЛ: в архиве нет db.sql"; exit 1; }
[[ -f "${WORK}/data.tar.gz" ]] || { echo "ПРОВАЛ: в архиве нет data.tar.gz"; exit 1; }
echo "   ок, дамп $(numfmt --to=iec "$(stat -c%s "${WORK}/db.sql")")"

echo "== 2. Содержимое дампа"
for t in mailboxes conversations threads users attachments; do
    if grep -q "CREATE TABLE \`${t}\`" "${WORK}/db.sql"; then
        echo "   ок: таблица ${t}"
    else
        echo "   ПРОВАЛ: в дампе нет таблицы ${t}"; exit 1
    fi
done

echo "== 3. Реальный импорт во временную БД"
docker run -d --rm --name fs-restore-test \
    -e MARIADB_ROOT_PASSWORD=resttest \
    -e MARIADB_DATABASE=freescout mariadb:11.4 >/dev/null
echo -n "   ждём старта БД"
for _ in $(seq 1 60); do
    if docker exec fs-restore-test mariadb -uroot -presttest -e 'SELECT 1' &>/dev/null; then break; fi
    echo -n "."; sleep 2
done
echo

docker exec -i fs-restore-test mariadb -uroot -presttest freescout < "${WORK}/db.sql"

CONV=$(docker exec fs-restore-test mariadb -uroot -presttest freescout \
    -N -e 'SELECT COUNT(*) FROM conversations')
MBOX=$(docker exec fs-restore-test mariadb -uroot -presttest freescout \
    -N -e 'SELECT COUNT(*) FROM mailboxes')
docker stop fs-restore-test >/dev/null

echo "   импортировано: ${MBOX} ящиков, ${CONV} диалогов"
[[ "${CONV}" -gt 0 ]] || { echo "ПРОВАЛ: диалогов ноль — бэкап пустой"; exit 1; }

echo "== 4. Вложения"
tar -tzf "${WORK}/data.tar.gz" | head -5
FILES=$(tar -tzf "${WORK}/data.tar.gz" | wc -l)
echo "   файлов в архиве данных: ${FILES}"

echo
echo "ПРОВЕРКА ПРОЙДЕНА: ${ARCHIVE} разворачивается."
echo "Отдельно убедитесь, что у вас есть свежий env-*.age от той же даты —"
echo "без APP_KEY из него пароли почтовых ящиков не расшифруются."

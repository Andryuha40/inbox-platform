#!/bin/bash
# Самопроверка личного аккаунта Telegram: путь сообщения шлюз → очередь на диске →
# приложение → переписка, плюс разбор списков и писем с оформлением.
# Ни в чей аккаунт не входит и никому ничего не отправляет; после себя убирает.
#
#   bash scripts/tguser-selftest.sh
set -u
cd "$(dirname "$0")/.." || exit 1
export MSYS_NO_PATHCONV=1

X="docker exec -u nginx inbox-app php /data/scripts/tguser-selftest.php"
docker ps --format '{{.Names}}' | grep -qx inbox-tguser || { echo "ОСТАНОВ: шлюз inbox-tguser не запущен"; exit 1; }
docker cp scripts/tguser-selftest.php inbox-app:/data/scripts/ >/dev/null

J=$($X setup) || { echo "ОСТАНОВ: не завелось проверочное подключение"; exit 1; }
ID=$(echo "$J" | sed -n 's/.*"id":\([0-9]*\).*/\1/p')
URL=$(echo "$J" | sed -n 's/.*"url":"\([^"]*\)".*/\1/p' | sed 's#\/#/#g')
SECRET=$(echo "$J" | sed -n 's/.*"secret":"\([^"]*\)".*/\1/p')
echo "проверочное подключение $ID"

STATE=./tguser-state
NOW=$(date +%s)
PNG='iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='
PEER='{"id":2000000001,"first_name":"Проверка","last_name":"Шлюза","username":"selftest_peer","phone":""}'
# Подключение «не активно»: шлюз не пытается войти в Telegram, только доставляет очередь.
echo "{\"webhook_url\":\"$URL\",\"webhook_secret\":\"$SECRET\",\"active\":false}" > "$STATE/accounts/$ID.json"
echo "{\"message_id\":900001,\"date\":$NOW,\"out\":false,\"peer\":$PEER,\"text\":\"Привет из шлюза\",\"files\":[{\"name\":\"photo.jpg\",\"mime\":\"image/png\",\"data\":\"$PNG\"}]}" \
    > "$STATE/spool/$ID-$(date +%s%N)-900001.json"
sleep 1
echo "{\"message_id\":900002,\"date\":$((NOW+1)),\"out\":true,\"peer\":$PEER,\"text\":\"Ответ с телефона\",\"files\":[]}" \
    > "$STATE/spool/$ID-$(date +%s%N)-900002.json"

for i in $(seq 1 30); do
  ls "$STATE"/spool/"$ID"-*.json >/dev/null 2>&1 || break
  sleep 1
done
if ls "$STATE"/spool/"$ID"-*.json >/dev/null 2>&1; then
  echo "  СБОЙ  — очередь шлюза не разошлась за 30 с:"; docker logs --tail 5 inbox-tguser
fi

$X check "$ID"; RC=$?
rm -f "$STATE/accounts/$ID.json" "$STATE"/spool/"$ID"-*.json "$STATE"/rejected/"$ID"-*.json
echo "Уборка"
$X cleanup "$ID" || RC=1
exit $RC

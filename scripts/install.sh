#!/bin/bash
# Установка на чистый сервер Ubuntu 22.04/24.04 (или Debian 12) одной командой.
#
#   sudo bash scripts/install.sh --domain inbox.example.com --email admin@example.com
#   sudo bash scripts/install.sh --local            # проверка на своей машине, http://localhost
#
# Что делает: ставит Docker (если его нет), готовит .env со случайными паролями,
# поднимает стек, ставит надстройки и проверяет, что система отвечает.
# Повторный запуск безопасен: готовый .env не перезаписывается.
set -u
cd "$(dirname "$0")/.." || exit 1
ROOT="$(pwd)"

DOMAIN=""; EMAIL=""; LOCAL=0; BEHIND=0; APP_PORT=8081; TZ_VALUE="${TZ:-Europe/Moscow}"
while [ $# -gt 0 ]; do
  case "$1" in
    --domain) DOMAIN="${2:-}"; shift 2 ;;
    --email)  EMAIL="${2:-}"; shift 2 ;;
    --tz)     TZ_VALUE="${2:-}"; shift 2 ;;
    --local)  LOCAL=1; shift ;;
    # Порты 80 и 443 заняты чужим веб-сервером: свой Caddy не поднимаем,
    # приложение слушает только локальный порт, сертификат остаётся за тем прокси.
    --behind-proxy) BEHIND=1; shift
                    case "${1:-}" in [0-9]*) APP_PORT="$1"; shift ;; esac ;;
    *) echo "Неизвестный ключ: $1"; exit 1 ;;
  esac
done

# Права root нужны только чтобы поставить Docker. Если он уже есть и пользователь
# имеет к нему доступ, установка проходит и без sudo — так удобно проверять продукт
# на своей машине, не раздавая себе лишних прав.
if ! command -v docker >/dev/null && [ "$(id -u)" != 0 ]; then
  echo "ОСТАНОВ: Docker не установлен — запустите через sudo, чтобы я мог его поставить"; exit 1
fi
if [ "$LOCAL" = 0 ] && [ -z "$DOMAIN" ]; then
  echo "ОСТАНОВ: укажите --domain inbox.example.com или --local"; exit 1
fi
# За чужим прокси сертификат получаем не мы, поэтому почта для Let's Encrypt не нужна —
# но администратора на неё всё равно заводим, поэтому адрес спрашиваем.
if [ "$LOCAL" = 0 ] && [ -z "$EMAIL" ]; then
  echo "ОСТАНОВ: укажите --email — на него заводится администратор"; exit 1
fi

say() { echo; echo "=== $* ==="; }
rand() { tr -dc 'A-Za-z0-9' < /dev/urandom | head -c "${1:-24}"; }

say "1. Docker"
if ! command -v docker >/dev/null; then
  echo "ставлю Docker из официального репозитория"
  install -m 0755 -d /etc/apt/keyrings
  curl -fsSL https://download.docker.com/linux/ubuntu/gpg -o /etc/apt/keyrings/docker.asc || exit 1
  chmod a+r /etc/apt/keyrings/docker.asc
  . /etc/os-release
  echo "deb [arch=$(dpkg --print-architecture) signed-by=/etc/apt/keyrings/docker.asc] https://download.docker.com/linux/ubuntu ${UBUNTU_CODENAME:-$VERSION_CODENAME} stable" \
    > /etc/apt/sources.list.d/docker.list
  DEBIAN_FRONTEND=noninteractive apt-get update -qq
  DEBIAN_FRONTEND=noninteractive apt-get install -y -qq docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin || exit 1
fi
docker compose version >/dev/null 2>&1 || { echo "ОСТАНОВ: нет docker compose"; exit 1; }
echo "docker: $(docker --version)"

say "2. Настройки (.env)"
if [ -f .env ]; then
  echo ".env уже есть — оставляю как есть"
else
  cp .env.example .env
  DB_PASS=$(rand 28); DB_ROOT=$(rand 28); ADMIN_PASS=$(rand 16)
  if [ "$LOCAL" = 1 ]; then
    SITE=":80"; APP_URL="http://localhost"; HOSTS="localhost,127.0.0.1"; ACME=""
    # Не admin@localhost: адрес без домена не проходит проверку, и администратор
    # тогда не создаётся — при этом в журнале написано, что создался.
    ADMIN_EMAIL="admin@example.com"
  else
    SITE="https://$DOMAIN"; APP_URL="https://$DOMAIN"; HOSTS="$DOMAIN,localhost,127.0.0.1"; ACME="$EMAIL"
    ADMIN_EMAIL="$EMAIL"
  fi
  if [ "$BEHIND" = 1 ]; then
    # Порт для чужого прокси и склейка файлов compose: дальше docker compose
    # подхватывает оба файла сам, из переменной COMPOSE_FILE.
    printf '\n# Установка за существующим прокси\nAPP_PORT=%s\nCOMPOSE_FILE=docker-compose.yml:docker-compose.behind-proxy.yml\n' \
      "$APP_PORT" >> .env
  fi
  sed -i \
    -e "s|^SITE_ADDRESS=.*|SITE_ADDRESS=$SITE|" \
    -e "s|^APP_URL=.*|APP_URL=$APP_URL|" \
    -e "s|^TRUSTED_HOSTS=.*|TRUSTED_HOSTS=$HOSTS|" \
    -e "s|^ACME_EMAIL=.*|ACME_EMAIL=$ACME|" \
    -e "s|^DB_PASS=.*|DB_PASS=$DB_PASS|" \
    -e "s|^DB_ROOT_PASS=.*|DB_ROOT_PASS=$DB_ROOT|" \
    -e "s|^ADMIN_EMAIL=.*|ADMIN_EMAIL=$ADMIN_EMAIL|" \
    -e "s|^ADMIN_PASS=.*|ADMIN_PASS=$ADMIN_PASS|" \
    -e "s|^TZ=.*|TZ=$TZ_VALUE|" .env
  chmod 600 .env
  echo "пароли придуманы и записаны в .env (права 600)"
fi

say "3. Запуск"
mkdir -p data db logs caddy/data caddy/config backups
docker compose pull -q 2>/dev/null || docker compose pull
docker compose up -d || exit 1

echo "жду, пока приложение поднимется (до 5 минут при первом запуске)"
OK=0
for i in $(seq 1 60); do
  code=$(docker exec inbox-app curl -s -o /dev/null -w '%{http_code}' --max-time 10 \
         -H 'X-Forwarded-Proto: https' http://127.0.0.1/login 2>/dev/null)
  if [ "$code" = 200 ]; then OK=1; echo "приложение отвечает (через $((i*5)) с)"; break; fi
  sleep 5
done
[ "$OK" = 1 ] || { echo "СБОЙ: приложение не поднялось. Смотрите: docker compose logs app"; exit 1; }

# Образ заводит администратора сам, но делает это молча и не проверяет результат:
# адрес, не прошедший проверку, оставляет систему вообще без пользователей,
# а в журнале всё равно написано «создан». Проверяем сами и при необходимости заводим.
USERS=$(docker exec -u nginx inbox-app php -r \
  'require "/www/html/vendor/autoload.php"; $a = require "/www/html/bootstrap/app.php";
   $a->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); echo App\User::count();' 2>/dev/null)
if [ "${USERS:-0}" = 0 ]; then
  echo "администратора нет — создаю"
  A_EMAIL=$(grep '^ADMIN_EMAIL=' .env | cut -d= -f2-)
  A_PASS=$(grep '^ADMIN_PASS=' .env | cut -d= -f2-)
  A_FIRST=$(grep '^ADMIN_FIRST_NAME=' .env | cut -d= -f2-)
  A_LAST=$(grep '^ADMIN_LAST_NAME=' .env | cut -d= -f2-)
  docker exec -u nginx inbox-app php /www/html/artisan freescout:create-user \
    --role=admin --firstName="${A_FIRST:-Admin}" --lastName="${A_LAST:-User}" \
    --email="$A_EMAIL" --password="$A_PASS" --no-interaction 2>&1 | tail -2
  USERS=$(docker exec -u nginx inbox-app php -r \
    'require "/www/html/vendor/autoload.php"; $a = require "/www/html/bootstrap/app.php";
     $a->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); echo App\User::count();' 2>/dev/null)
  [ "${USERS:-0}" = 0 ] && { echo "СБОЙ: администратор не создался — войти будет некем"; exit 1; }
fi
echo "пользователей в системе: $USERS"

say "4. Надстройки"
bash scripts/install-modules.sh || exit 1

say "5. Проверка снаружи"
URL=$(grep '^APP_URL=' .env | cut -d= -f2-)
if [ "$BEHIND" = 1 ]; then
  LOC=$(curl -s -o /dev/null -m 15 -H 'X-Forwarded-Proto: https' -w '%{http_code}' \
        "http://127.0.0.1:$APP_PORT/login" 2>/dev/null)
  echo "локальный порт 127.0.0.1:$APP_PORT -> ${LOC:-нет ответа}"
  [ "$LOC" = 200 ] || echo "ВНИМАНИЕ: приложение не отвечает на своём порту — смотрите docker compose logs app"
  echo
  echo "Осталось направить сюда ваш прокси. Для Caddy:"
  echo "    ${URL#https://} {"
  echo "        reverse_proxy 127.0.0.1:$APP_PORT {"
  echo "            header_up X-Forwarded-Proto https"
  echo "        }"
  echo "    }"
  echo "Признак схемы обязателен: без него ссылки построятся по http и браузер их заблокирует."
else
  EXT=$(curl -s -o /dev/null -m 20 -w '%{http_code}' "$URL/login" 2>/dev/null)
  echo "$URL/login -> ${EXT:-нет ответа}"
  if [ "$EXT" != 200 ]; then
    echo "ВНИМАНИЕ: снаружи страница пока не открывается."
    echo "Проверьте: запись DNS указывает на этот сервер, порты 80 и 443 открыты в фаерволе,"
    echo "и сертификат успел выписаться: docker compose logs caddy | tail -30"
  fi
fi

say "Готово"
echo "Адрес:     $URL"
echo "Вход:      $(grep '^ADMIN_EMAIL=' .env | cut -d= -f2-)"
echo "Пароль:    $(grep '^ADMIN_PASS=' .env | cut -d= -f2-)"
echo
echo "Дальше:"
echo "  1. Войдите и смените пароль администратора."
echo "  2. Подключите почтовый ящик: Управление → Ящики → Добавить."
echo "  3. Оформление под свою компанию: Управление → Настройки → Оформление."
echo "  4. ИИ-помощник: пункт «ИИ-помощник» в меню → «Настройки модели», впишите свой ключ."
echo "  5. Резервные копии: docs/backup.md — настраиваются отдельно, по умолчанию их нет."

#!/bin/bash
# Установка и обновление надстроек (модулей) в работающем контейнере.
#
#   bash scripts/install-modules.sh            # все модули из ./modules
#   bash scripts/install-modules.sh Brand      # только названные
#
# Почему не просто «скопировать файлы»:
#   - копировать нужно от имени пользователя приложения. Файлы, созданные от root,
#     приложение потом не перезапишет и не удалит — это уже стоило нам сломанных вложений;
#   - список модулей закэширован: без сброса кэша новая папка не видна;
#   - собранный файл стилей тоже закэширован, поэтому сброс делается дважды;
#   - папка Public отдаётся по ссылке public/modules/<alias>, её надо создать;
#   - перед изменениями снимается копия, и при неудачной проверке файлы возвращаются.
set -u
cd "$(dirname "$0")/.." || exit 1

# Git Bash на Windows подменяет абсолютные пути в аргументах на windows-овые
# (/data/scripts превращается в C:/...). На Linux переменная ни на что не влияет,
# а продукт должно быть можно проверить и на своей машине.
export MSYS_NO_PATHCONV=1
export MSYS2_ARG_CONV_EXCL='*'

APP_CONTAINER="${APP_CONTAINER:-inbox-app}"
X="docker exec -u nginx ${APP_CONTAINER}"
# Отдельная форма для команд, которым подаётся поток: без -i docker exec не читает stdin,
# и распаковка получала пустоту вместо архива.
XI="docker exec -i -u nginx ${APP_CONTAINER}"
STAMP=$(date +%Y%m%d-%H%M%S)
BOOT='require "/www/html/vendor/autoload.php"; $app = require "/www/html/bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();'

# Признак https обязателен: при работе по публичному https-адресу приложение
# на обычный http-запрос отвечает перенаправлением, и проверка сочла бы это поломкой.
http_code() { docker exec "$APP_CONTAINER" curl -s -o /dev/null -w '%{http_code}' --max-time 20 \
    -H 'X-Forwarded-Proto: https' "http://127.0.0.1$1"; }

docker ps --format '{{.Names}}' | grep -qx "$APP_CONTAINER" || {
  echo "ОСТАНОВ: контейнер $APP_CONTAINER не запущен"; exit 1; }

BASE=$(http_code /login)
echo "страница входа до установки: $BASE"
[ "$BASE" = 200 ] || { echo "ОСТАНОВ: приложение и до установки не отвечает 200"; exit 1; }

MODULES=("$@")
if [ ${#MODULES[@]} -eq 0 ]; then
  MODULES=()
  for d in modules/*/; do MODULES+=("$(basename "$d")"); done
fi
echo "модули: ${MODULES[*]}"

# Вспомогательные скрипты проверки живут внутри тома данных: в /tmp контейнера
# они пропадают при каждом пересоздании.
$X mkdir -p /data/scripts
for f in scripts/lint-module.php scripts/render-page.php; do
  [ -f "$f" ] && docker cp "$f" "${APP_CONTAINER}:/data/scripts/" >/dev/null
done
$X chown -R nginx:www-data /data/scripts 2>/dev/null || true

for NAME in "${MODULES[@]}"; do
  SRC="modules/$NAME"
  [ -f "$SRC/module.json" ] || { echo "ПРОПУСК $NAME: нет module.json"; continue; }
  # Через sed, а не grep -P: PCRE нет в busybox и в некоторых сборках grep.
  ALIAS=$(sed -n 's/.*"alias"[[:space:]]*:[[:space:]]*"\([^"]*\)".*/\1/p' "$SRC/module.json" | head -1)
  TARGET="/data/Modules/$NAME"
  BACKUP="/data/module-backups/$NAME-$STAMP"

  echo
  echo "=== $NAME ==="
  # Подготовка: распаковываем во временную папку и проверяем файлы ДО изменений.
  tar czf - -C modules "$NAME" | $XI sh -c "rm -rf /tmp/stage-$NAME && mkdir -p /tmp/stage-$NAME && tar xzf - -C /tmp/stage-$NAME"
  if $X test -f /data/scripts/lint-module.php; then
    $X php /data/scripts/lint-module.php "/tmp/stage-$NAME/$NAME" || { echo "ОСТАНОВ: ошибки в файлах $NAME"; exit 1; }
  fi

  FRESH=0
  if $X test -d "$TARGET"; then
    $X sh -c "mkdir -p /data/module-backups && cp -a '$TARGET' '$BACKUP'" || { echo "ОСТАНОВ: копия не снята"; exit 1; }
    echo "копия прежней версии: $BACKUP"
  else
    FRESH=1
  fi

  # Файлы кладём поверх, папку не удаляем: удаление папки включённого модуля
  # оставляет его провайдер в кэшах и роняет приложение в 500.
  $X mkdir -p "$TARGET"
  $X sh -c "cp -a '/tmp/stage-$NAME/$NAME'/. '$TARGET'/" || { echo "ОСТАНОВ: файлы не скопированы"; exit 1; }
  # Код, которого в новой версии нет, убираем: иначе удалённый контроллер или маршрут
  # продолжает работать на сервере. Трогаем только .php — загруженные картинки
  # оформления лежат в той же папке и должны остаться.
  $X sh -c "cd '$TARGET' && find . -name '*.php' | while read -r f; do [ -e '/tmp/stage-$NAME/$NAME/'\"\$f\" ] || { rm -f \"\$f\"; echo \"убран устаревший файл: \$f\"; }; done; find . -depth -type d -empty -not -path './Public*' -delete"
  $X sh -c "rm -rf /tmp/stage-$NAME"

  if [ "$FRESH" = 1 ]; then
    $X php -r "$BOOT"'DB::table("modules")->updateOrInsert(["alias" => "'"$ALIAS"'"], ["active" => 1, "activated" => 0]);'
    $X php /www/html/artisan freescout:clear-cache >/dev/null 2>&1
    $X php /www/html/artisan module:enable "$NAME" 2>&1 | tail -1
  fi

  # Публичная папка модуля отдаётся по ссылке public/modules/<alias>.
  $X sh -c "[ ! -d '$TARGET/Public' ] || [ -e '/www/html/public/modules/$ALIAS' ] || ln -s '$TARGET/Public' '/www/html/public/modules/$ALIAS'"
  # Загруженные картинки оформления пишет приложение — папка должна быть ему доступна.
  $X sh -c "[ ! -d '$TARGET/Public' ] || chown -R nginx:www-data '$TARGET'" 2>/dev/null || true

  # Миграции модуля: только добавляют таблицы. --force обязателен, иначе в рабочем
  # окружении artisan молча отменяет операцию («Aborted»).
  if $X test -d "$TARGET/Database/Migrations"; then
    $X php /www/html/artisan module:migrate "$NAME" --force 2>&1 | tail -2
  fi
done

# Дважды: первый сброс подхватывает новые файлы, второй пересобирает файл стилей.
$X php /www/html/artisan freescout:clear-cache >/dev/null 2>&1
$X php /www/html/artisan freescout:clear-cache >/dev/null 2>&1
# php-fpm держит прежний разбор файлов ещё пару секунд (opcache revalidate_freq).
sleep 3

echo
AFTER=$(http_code /login)
echo "страница входа после установки: $AFTER"
[ "$AFTER" = 200 ] || { echo "СБОЙ: приложение отвечает $AFTER — смотрите docker compose logs app"; exit 1; }
$X php /www/html/artisan module:list 2>&1 | tail -n +2
echo "=== ГОТОВО ==="

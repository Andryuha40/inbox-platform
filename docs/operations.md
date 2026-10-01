# Обслуживание

Здесь собрано то, что выясняется дорого: отказы, которые выглядят не тем, чем являются.

## Каждодневное

```bash
cd /opt/inbox-platform
docker compose ps                     # все ли контейнеры подняты
docker compose logs -f app            # что делает приложение
docker compose logs --tail 50 caddy   # сертификат, обращения снаружи
df -h /                               # место: когда кончится, встанет всё и сразу
```

## Обновление

Порядок важен: сначала копия, потом изменения.

```bash
bash scripts/backup.sh                 # копия
git pull                               # новые версии надстроек
bash scripts/install-modules.sh        # с проверками; при сбое вернёт прежние файлы
```

Обновление **ядра** — отдельное действие. Версия закреплена в `.env` (`APP_VERSION`)
намеренно: иначе перезапуск по любой причине мог бы привести к незапланированной
миграции базы. Порядок:

```bash
bash scripts/backup.sh
sed -i 's/^APP_VERSION=.*/APP_VERSION=НОВАЯ/' .env
docker compose up -d app
docker compose logs -f app             # дождаться окончания миграций
```

## Отказы, которые выглядят не тем, чем являются

**Письма перестали приходить.** Проверять в первую очередь планировщик — забор почты
висит на нём:

```bash
docker exec -u nginx inbox-app php /www/html/artisan freescout:fetch-emails
```

Команда покажет каждую папку по очереди. Если вручную почта забирается, а сама не
приходит — дело в планировщике контейнера (`SCHEDULER_TYPE: service` в compose).

**Вложения не открываются или не загружаются.** Почти всегда это права на файлы:
кто-то запустил artisan от root, и созданные папки стали недоступны приложению.

```bash
docker exec inbox-app chown -R nginx:www-data /data/storage
```

Правило: всё, что делается внутри контейнера, делается `docker exec -u nginx`.

**Страница входа отвечает 302 вместо 200 при проверке.** Это не поломка: при работе
по https приложение перенаправляет обычные http-запросы. В проверках шлите признак схемы:

```bash
docker exec inbox-app curl -s -o /dev/null -w '%{http_code}\n' \
  -H 'X-Forwarded-Proto: https' http://127.0.0.1/login
```

**Изменили файл модуля — на странице по-прежнему старое.** Два кэша: список модулей
и собранный файл стилей. Сбрасывать дважды, и дать php-fpm пару секунд:

```bash
docker exec -u nginx inbox-app php /www/html/artisan freescout:clear-cache
docker exec -u nginx inbox-app php /www/html/artisan freescout:clear-cache
sleep 3
```

**Миграция модуля «молча отменилась» (`Aborted`).** В рабочем окружении artisan
спрашивает подтверждение с клавиатуры. Нужен `--force`:

```bash
docker exec -u nginx inbox-app php /www/html/artisan module:migrate ИмяМодуля --force
```

**Удалили папку включённого модуля — всё легло в 500.** Провайдер модуля остаётся
в двух кэшах, и приложение ищет несуществующий класс даже при запуске artisan.
Поэтому `install-modules.sh` никогда не удаляет папку, а кладёт файлы поверх.
Если уже случилось — вернуть папку из `/data/module-backups/` и сбросить кэши файлами:

```bash
docker exec inbox-app rm -f /www/html/bootstrap/cache/*_module.php
docker exec inbox-app sh -c 'rm -rf /www/html/storage/framework/cache/data/*'
```

**Система открывается, но «за паролем пусто».** Если перед системой стоит туннель
или прокси, смотрите не на приложение, а на путь до него: порт может слушаться,
а за ним уже никого (например, остался мёртвый сеанс проброса). Признак — приложение
внутри отвечает 200, а снаружи ничего.

## Журналы

```bash
docker compose logs app | tail -100                      # приложение
docker exec inbox-app tail -50 /logs/laravel/laravel.log # ошибки PHP
docker exec inbox-caddy tail -50 /data/access.log        # обращения снаружи
```

Журнал обращений отвечает на главный вопрос при жалобе «не могу зайти»: дошёл ли
человек до сервера вообще. Если его запросов там нет — причина на его стороне
(кэш DNS, сеть, неверный адрес), и чинить сервер бесполезно.

## Что проверять раз в месяц

- Разворачивается ли резервная копия: `bash scripts/restore-test.sh <копия> <ключ>`.
- Сколько осталось места на диске и сколько занимают копии.
- Срок сертификата (должен продлеваться сам):
  `echo | openssl s_client -connect ваш-домен:443 2>/dev/null | openssl x509 -noout -enddate`
- Обновления ядра и образов: вышли ли, что в списке изменений.

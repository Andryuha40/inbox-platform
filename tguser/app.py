"""
Шлюз личного аккаунта Telegram для раздела «Мессенджеры».

Бот Telegram видит только то, что написали ему самому, и не может написать первым.
Личный аккаунт — может: он работает по тому же протоколу, что приложение Telegram
на телефоне (MTProto). Этот протокол держит постоянное соединение, поэтому живёт
отдельным маленьким сервисом, а не внутри веб-приложения.

Что делает шлюз:
  - вход в аккаунт по номеру, коду из Telegram и, если включён, облачному паролю;
  - каждое новое личное сообщение (входящее и отправленное с телефона) — в систему,
    тем же вебхуком, что и боты; пока система недоступна, сообщения ждут в очереди
    на диске и не теряются;
  - отправка ответов сотрудников и сообщений первым — по @имени или номеру.

Наружу шлюз не открыт: его видит только приложение во внутренней сети docker.
Каждый запрос к нему подписан ключом из файла, который шлюз создаёт сам при первом
запуске (/shared/token); приложение читает тот же файл.

Группы, каналы, боты и служебные уведомления Telegram (в том числе коды входа от 777000)
в систему не попадают: только личная переписка с людьми.
"""

import asyncio
import base64
import collections
import hmac
import io
import json
import logging
import os
import random
import secrets
import shutil
import time
from urllib.parse import urlsplit

from aiohttp import ClientSession, ClientTimeout, web
from telethon import TelegramClient, errors, events, functions, types

STATE = os.environ.get('STATE_DIR', '/state')
SHARED = os.environ.get('SHARED_DIR', '/shared')
# Приложение во внутренней сети docker. Сообщения отдаём ему напрямую, а не через
# публичный адрес: так они доходят, даже если внешний прокси перезапускается.
APP_INTERNAL = os.environ.get('APP_INTERNAL', 'http://app').rstrip('/')
PORT = int(os.environ.get('PORT', '8080'))

# Служебный аккаунт Telegram: от него приходят коды входа. Им не место в переписке
# компании — код, увиденный сотрудником, это вход в чужой аккаунт.
SERVICE_USER_ID = 777000
# Файлы крупнее не скачиваем: их держит память, а сотруднику проще открыть Telegram.
MAX_FILE = 20 * 1024 * 1024
# Незавершённый вход (ждёт код или пароль) живёт столько секунд.
PENDING_TTL = 15 * 60
CAPTION_MAX = 1024
TEXT_MAX = 4096

logging.basicConfig(level=logging.INFO, format='%(asctime)s %(levelname)s %(message)s')
log = logging.getLogger('tguser')
# Telethon подробно пишет о каждом переподключении — оставляем только важное.
logging.getLogger('telethon').setLevel(logging.WARNING)

for d in ('accounts', 'sessions', 'pending', 'spool'):
    os.makedirs(os.path.join(STATE, d), exist_ok=True)
os.makedirs(SHARED, exist_ok=True)


def load_token() -> str:
    path = os.path.join(SHARED, 'token')
    if not os.path.exists(path):
        with open(path, 'w') as f:
            f.write(secrets.token_hex(24))
        # Файл читает приложение, которое работает под своим пользователем.
        os.chmod(path, 0o644)
    with open(path) as f:
        return f.read().strip()


TOKEN = load_token()


def account_cfg_path(aid: int) -> str:
    return os.path.join(STATE, 'accounts', '%d.json' % aid)


def session_path(aid: int) -> str:
    # Telethon сам добавляет «.session».
    return os.path.join(STATE, 'sessions', str(aid))


def pending_path(login: str) -> str:
    return os.path.join(STATE, 'pending', login)


def save_json(path: str, data: dict) -> None:
    tmp = path + '.tmp'
    with open(tmp, 'w') as f:
        json.dump(data, f, ensure_ascii=False)
    os.chmod(tmp, 0o600)
    os.replace(tmp, path)


def person(user) -> dict:
    return {
        'id': int(user.id),
        'first_name': getattr(user, 'first_name', '') or '',
        'last_name': getattr(user, 'last_name', '') or '',
        'username': getattr(user, 'username', '') or '',
        'phone': getattr(user, 'phone', '') or '',
    }


def new_client(path: str, api_id: int, api_hash: str) -> TelegramClient:
    return TelegramClient(
        path, api_id, api_hash,
        # Так сеанс называется в «Настройки → Устройства» на телефоне — человек должен
        # узнать его и не принять за взлом.
        device_model='Inbox — рабочие сообщения', system_version='server', app_version='1.0',
        lang_code='ru', system_lang_code='ru',
        # После перерыва (перезапуск сервера) дозабрать то, что пришло, пока шлюз молчал.
        catch_up=True,
        connection_retries=None, retry_delay=5, auto_reconnect=True,
    )


def error_code(e: Exception):
    """Ошибка Telegram — в короткий код и человеческую причину для приложения."""
    if isinstance(e, errors.FloodWaitError):
        return 'flood_wait', 'Telegram просит подождать %d с — слишком много действий подряд' % e.seconds, e.seconds
    if isinstance(e, errors.PeerFloodError):
        return 'peer_flood', ('Telegram временно запретил этому аккаунту писать незнакомым: '
                              'слишком много сообщений новым людям'), 0
    if isinstance(e, (errors.UserIsBlockedError, errors.YouBlockedUserError)):
        return 'blocked', 'человек заблокировал этот аккаунт', 0
    if isinstance(e, (errors.InputUserDeactivatedError, errors.UserDeactivatedError)):
        return 'deactivated', 'аккаунт человека удалён', 0
    if isinstance(e, errors.UserPrivacyRestrictedError):
        return 'privacy', 'человек запретил писать ему тем, кого нет в его контактах', 0
    if isinstance(e, (errors.AuthKeyUnregisteredError, errors.SessionRevokedError,
                      errors.SessionExpiredError, errors.AuthKeyDuplicatedError)):
        return 'session_expired', 'вход в аккаунт завершён — подключите аккаунт заново', 0
    if isinstance(e, errors.ChatWriteForbiddenError):
        return 'forbidden', 'писать в этот чат нельзя', 0
    return 'error', (type(e).__name__ + ': ' + str(e))[:300], 0


class Account:
    """Один подключённый личный аккаунт: соединение с Telegram и пересылка в систему."""

    def __init__(self, aid: int, cfg: dict):
        self.id = aid
        self.cfg = cfg
        self.client = None
        self.me = cfg.get('me') or {}
        self.error = ''
        # Номера сообщений, отправленных отсюда: Telegram может показать их и как
        # «отправлено с другого устройства», а в переписке они уже есть.
        self.sent = collections.deque(maxlen=500)
        self.contacts_cache = (0.0, [])

    async def start(self) -> None:
        client = new_client(session_path(self.id), int(self.cfg['api_id']), self.cfg['api_hash'])
        await client.connect()
        if not await client.is_user_authorized():
            await client.disconnect()
            self.error = 'session_expired'
            raise RuntimeError('session_expired')
        me = await client.get_me()
        self.me = person(me)
        self.cfg['me'] = self.me
        save_json(account_cfg_path(self.id), self.cfg)
        client.add_event_handler(self.on_message, events.NewMessage())
        self.client = client
        self.error = ''
        log.info('аккаунт %d подключён', self.id)

    async def stop(self) -> None:
        if self.client:
            try:
                await self.client.disconnect()
            except Exception:
                pass
        self.client = None

    async def on_message(self, event) -> None:
        try:
            await self.forward(event)
        except Exception as e:  # сбой одного сообщения не должен ронять приём остальных
            log.exception('аккаунт %d: сообщение %s не разобрано: %s', self.id, getattr(event, 'id', '?'), e)

    async def forward(self, event) -> None:
        if not event.is_private:
            return
        chat = await event.get_chat()
        if not isinstance(chat, types.User):
            return
        if chat.id == SERVICE_USER_ID or chat.bot or chat.is_self or getattr(chat, 'support', False):
            return
        if event.out:
            # Ответ из системы: Telegram может прислать его и как событие — пропускаем.
            await asyncio.sleep(1.5)
            if event.id in self.sent:
                return

        msg = event.message
        text = msg.message or ''
        files = []
        note = ''
        if msg.media and not isinstance(msg.media, types.MessageMediaWebPage):
            note, file = await self.media(msg)
            if file:
                files.append(file)
        if not text and not files and not note:
            return

        payload = {
            'message_id': msg.id,
            'date': int(msg.date.timestamp()),
            'out': bool(event.out),
            'peer': person(chat),
            'text': text if text else note,
            'files': files,
        }
        if text and note:
            payload['text'] = text + '\n' + note
        spool(self.id, payload)

    async def media(self, msg):
        """Файл сообщения: (пометка для текста, файл или None)."""
        if isinstance(msg.media, types.MessageMediaGeo) or isinstance(msg.media, types.MessageMediaGeoLive):
            return '[Геопозиция — откройте чат в Telegram, чтобы посмотреть]', None
        if isinstance(msg.media, types.MessageMediaContact):
            c = msg.media
            return '[Контакт: %s %s %s]' % (c.first_name or '', c.last_name or '', c.phone_number or ''), None
        if isinstance(msg.media, types.MessageMediaPoll):
            return '[Опрос — откройте чат в Telegram, чтобы посмотреть]', None
        if msg.sticker:
            return '[Стикер %s]' % (getattr(msg.file, 'emoji', '') or ''), None
        f = msg.file
        if f is None:
            return '[Вложение, которое система не умеет показывать — откройте чат в Telegram]', None
        size = f.size or 0
        name = f.name or ''
        mime = f.mime_type or 'application/octet-stream'
        if msg.photo:
            name, mime = 'photo.jpg', 'image/jpeg'
        elif not name:
            ext = f.ext or ''
            kind = 'voice' if msg.voice else 'video_note' if msg.video_note else 'video' if msg.video else 'file'
            name = kind + ext
        if size > MAX_FILE:
            return '[Файл «%s» больше 20 МБ — откройте чат в Telegram, чтобы скачать]' % name, None
        data = await msg.download_media(file=bytes)
        if not data:
            return '[Файл «%s» не скачался — откройте чат в Telegram]' % name, None
        return '', {'name': name, 'mime': mime, 'data': base64.b64encode(data).decode()}

    async def entity(self, peer):
        """Собеседник по номеру Telegram. Номер без «ключа доступа» Telegram не примет —
        ключ хранится в сеансе с того раза, как человек писал или был найден поиском."""
        try:
            return await self.client.get_input_entity(int(peer))
        except ValueError:
            # Сеанс мог потерять ключ (новая установка) — перечитываем список чатов.
            await self.client.get_dialogs(limit=200)
            return await self.client.get_input_entity(int(peer))

    async def send(self, peer, text: str, files: list) -> list:
        entity = await self.entity(peer)
        ids = []
        uploads = []
        for f in files:
            raw = io.BytesIO(base64.b64decode(f['data']))
            raw.name = f.get('name') or 'file'
            uploads.append((raw, (f.get('mime') or '').startswith('image/')))

        # Одна картинка и короткий текст — одним сообщением, как присылают люди.
        if len(uploads) == 1 and uploads[0][1] and text and len(text) <= CAPTION_MAX:
            m = await self.client.send_file(entity, uploads[0][0], caption=text, parse_mode=None)
            self.sent.append(m.id)
            return [m.id]
        if text:
            m = await self.client.send_message(entity, text[:TEXT_MAX], parse_mode=None, link_preview=True)
            self.sent.append(m.id)
            ids.append(m.id)
        for raw, is_image in uploads:
            m = await self.client.send_file(entity, raw, force_document=not is_image)
            self.sent.append(m.id)
            ids.append(m.id)
        return ids

    async def contacts(self) -> list:
        at, cached = self.contacts_cache
        if time.time() - at < 600:
            return cached
        result = await self.client(functions.contacts.GetContactsRequest(hash=0))
        users = list(getattr(result, 'users', []) or [])
        self.contacts_cache = (time.time(), users)
        return users

    async def resolve(self, query: str):
        """Найти человека по @имени, ссылке t.me или номеру телефона."""
        q = query.strip()
        if q.startswith('https://') or q.startswith('http://') or q.startswith('t.me/'):
            q = '@' + q.rstrip('/').rsplit('/', 1)[-1]
        digits = ''.join(ch for ch in q if ch.isdigit())
        if q.startswith('+') or (digits and len(digits) >= 10 and not q.startswith('@')):
            phone = digits
            for u in await self.contacts():
                if (u.phone or '') == phone:
                    return u
            # Номера нет в контактах: Telegram ищет по номеру только через «добавить контакт».
            # Добавляем, узнаём, кто это, и сразу убираем — записная книжка человека
            # не должна обрасти получателями рассылок.
            result = await self.client(functions.contacts.ImportContactsRequest(contacts=[
                types.InputPhoneContact(client_id=random.randrange(1, 2 ** 31), phone=phone,
                                        first_name=phone, last_name='')]))
            users = list(result.users or [])
            if not users:
                return None
            user = users[0]
            try:
                await self.client(functions.contacts.DeleteContactsRequest(id=[user]))
            except Exception:
                pass
            return user
        name = q.lstrip('@')
        try:
            entity = await self.client.get_entity(name)
        except (errors.UsernameNotOccupiedError, errors.UsernameInvalidError, ValueError):
            return None
        return entity if isinstance(entity, types.User) else None


accounts = {}
pending = {}
wake = asyncio.Event()


def spool(aid: int, payload: dict) -> None:
    """Сообщение — сначала на диск, потом в систему: перезапуск или недоступность
    приложения не должны стоить клиенту его сообщения. Telegram второй раз не пришлёт."""
    name = '%d-%d-%d.json' % (aid, time.time_ns(), payload['message_id'])
    path = os.path.join(STATE, 'spool', name)
    save_json(path, payload)
    wake.set()


async def deliver_loop():
    timeout = ClientTimeout(total=120)
    async with ClientSession(timeout=timeout) as http:
        while True:
            wake.clear()
            backoff = False
            for name in sorted(os.listdir(os.path.join(STATE, 'spool'))):
                if not name.endswith('.json'):
                    continue
                path = os.path.join(STATE, 'spool', name)
                aid = int(name.split('-', 1)[0])
                acc = accounts.get(aid)
                cfg = acc.cfg if acc else read_cfg(aid)
                if not cfg or not cfg.get('webhook_url'):
                    continue
                try:
                    with open(path) as f:
                        body = f.read()
                except OSError:
                    continue
                url = cfg['webhook_url']
                parts = urlsplit(url)
                target = (APP_INTERNAL + parts.path) if APP_INTERNAL else url
                headers = {
                    'Content-Type': 'application/json',
                    'X-Tguser-Secret': cfg.get('webhook_secret', ''),
                    'Host': parts.netloc,
                    'X-Forwarded-Proto': parts.scheme or 'https',
                }
                try:
                    async with http.post(target, data=body.encode(), headers=headers, allow_redirects=False) as r:
                        status = r.status
                except Exception as e:
                    log.warning('система недоступна (%s) — сообщения ждут в очереди', e)
                    backoff = True
                    break
                if 200 <= status < 300:
                    os.remove(path)
                elif status in (403, 404):
                    # Подключение удалено или секрет сменился: повтор ничего не даст.
                    log.error('система отклонила сообщение %s (код %d) — отложено в rejected', name, status)
                    os.makedirs(os.path.join(STATE, 'rejected'), exist_ok=True)
                    shutil.move(path, os.path.join(STATE, 'rejected', name))
                else:
                    log.warning('система ответила %d — повторим позже', status)
                    backoff = True
                    break
            try:
                await asyncio.wait_for(wake.wait(), timeout=30 if backoff else 10)
            except asyncio.TimeoutError:
                pass


def read_cfg(aid: int):
    try:
        with open(account_cfg_path(aid)) as f:
            return json.load(f)
    except (OSError, ValueError):
        return None


async def cleanup_loop():
    while True:
        await asyncio.sleep(60)
        now = time.time()
        for login, p in list(pending.items()):
            if now - p['created'] > PENDING_TTL:
                pending.pop(login, None)
                try:
                    await p['client'].disconnect()
                except Exception:
                    pass
                for ext in ('.session', '.session-journal'):
                    try:
                        os.remove(pending_path(login) + ext)
                    except OSError:
                        pass


# ---------------- HTTP

def ok(**data):
    return web.json_response(dict(ok=True, **data))


def fail(code: str, message: str = '', status: int = 200, **extra):
    return web.json_response(dict(ok=False, error=code, message=message, **extra), status=status)


@web.middleware
async def auth(request, handler):
    got = request.headers.get('X-Token', '')
    if not got or not hmac.compare_digest(got, TOKEN):
        return fail('forbidden', 'неверный ключ', status=403)
    try:
        return await handler(request)
    except web.HTTPException:
        raise
    except Exception as e:
        code, message, seconds = error_code(e)
        if code == 'error':
            log.exception('запрос %s', request.path)
        return fail(code, message, seconds=seconds)


async def health(request):
    return ok(accounts={str(a.id): {'running': a.client is not None and a.client.is_connected(), 'error': a.error}
                        for a in accounts.values()},
              spool=len(os.listdir(os.path.join(STATE, 'spool'))))


async def login_start(request):
    data = await request.json()
    api_id = int(str(data.get('api_id', '0')).strip() or 0)
    api_hash = str(data.get('api_hash', '')).strip()
    phone = ''.join(ch for ch in str(data.get('phone', '')) if ch.isdigit())
    login = secrets.token_hex(16)
    client = new_client(pending_path(login), api_id, api_hash)
    await client.connect()
    try:
        sent = await client.send_code_request(phone)
    except errors.ApiIdInvalidError:
        await client.disconnect()
        return fail('api_id_invalid', 'Telegram не узнал api_id и api_hash — скопируйте их с my.telegram.org ещё раз')
    except (errors.PhoneNumberInvalidError, errors.PhoneNumberUnoccupiedError):
        await client.disconnect()
        return fail('phone_invalid', 'Telegram не нашёл аккаунт с таким номером')
    except errors.PhoneNumberBannedError:
        await client.disconnect()
        return fail('phone_banned', 'этот номер заблокирован в Telegram')
    except Exception:
        await client.disconnect()
        raise
    pending[login] = {'client': client, 'phone': phone, 'hash': sent.phone_code_hash,
                      'api_id': api_id, 'api_hash': api_hash, 'created': time.time(), 'me': None}
    via = 'app' if isinstance(sent.type, types.auth.SentCodeTypeApp) else 'sms' \
        if isinstance(sent.type, types.auth.SentCodeTypeSms) else 'other'
    return ok(login=login, status='code', via=via)


def pending_or_none(data):
    return pending.get(str(data.get('login', '')))


async def login_code(request):
    data = await request.json()
    p = pending_or_none(data)
    if not p:
        return fail('login_expired', 'время на вход истекло — начните подключение заново')
    code = ''.join(ch for ch in str(data.get('code', '')) if ch.isdigit())
    try:
        me = await p['client'].sign_in(phone=p['phone'], code=code, phone_code_hash=p['hash'])
    except errors.SessionPasswordNeededError:
        return ok(status='password')
    except errors.PhoneCodeInvalidError:
        return fail('code_invalid', 'код не подошёл — проверьте и введите ещё раз')
    except errors.PhoneCodeExpiredError:
        return fail('code_expired', 'код устарел — начните подключение заново')
    p['me'] = person(me)
    return ok(status='ok', me=p['me'])


async def login_password(request):
    data = await request.json()
    p = pending_or_none(data)
    if not p:
        return fail('login_expired', 'время на вход истекло — начните подключение заново')
    try:
        me = await p['client'].sign_in(password=str(data.get('password', '')))
    except errors.PasswordHashInvalidError:
        return fail('password_invalid', 'облачный пароль не подошёл')
    p['me'] = person(me)
    return ok(status='ok', me=p['me'])


async def attach(request):
    aid = int(request.match_info['id'])
    data = await request.json()
    cfg = read_cfg(aid) or {}
    login = str(data.get('login', '') or '')
    if login:
        p = pending.pop(login, None)
        if not p or not p['me']:
            return fail('login_expired', 'время на вход истекло — начните подключение заново')
        await p['client'].disconnect()
        old = accounts.pop(aid, None)
        if old:
            await old.stop()
        for ext in ('.session', '.session-journal'):
            src = pending_path(login) + ext
            if os.path.exists(src):
                os.replace(src, session_path(aid) + ext)
        cfg.update({'api_id': p['api_id'], 'api_hash': p['api_hash'], 'me': p['me']})
    if not cfg.get('api_id') or not os.path.exists(session_path(aid) + '.session'):
        return fail('session_expired', 'вход в аккаунт не найден — подключите аккаунт заново')
    cfg['webhook_url'] = str(data.get('webhook_url', cfg.get('webhook_url', '')))
    cfg['webhook_secret'] = str(data.get('webhook_secret', cfg.get('webhook_secret', '')))
    cfg['active'] = True
    save_json(account_cfg_path(aid), cfg)

    acc = accounts.get(aid)
    if acc and acc.client:
        acc.cfg = cfg
    else:
        acc = Account(aid, cfg)
        try:
            await acc.start()
        except RuntimeError:
            return fail('session_expired', 'вход в аккаунт завершён (вышли на телефоне?) — подключите аккаунт заново')
        accounts[aid] = acc
    wake.set()
    return ok(me=acc.me)


async def stop(request):
    aid = int(request.match_info['id'])
    acc = accounts.pop(aid, None)
    if acc:
        await acc.stop()
    cfg = read_cfg(aid)
    if cfg:
        cfg['active'] = False
        save_json(account_cfg_path(aid), cfg)
    return ok()


async def status(request):
    aid = int(request.match_info['id'])
    acc = accounts.get(aid)
    cfg = read_cfg(aid)
    queued = len([n for n in os.listdir(os.path.join(STATE, 'spool')) if n.startswith('%d-' % aid)])
    if not acc or not acc.client:
        return ok(running=False, active=bool(cfg and cfg.get('active')), error=acc.error if acc else '',
                  me=(cfg or {}).get('me'), queued=queued)
    authorized = await acc.client.is_user_authorized()
    return ok(running=acc.client.is_connected(), authorized=authorized, active=True, me=acc.me, queued=queued)


def running(request):
    acc = accounts.get(int(request.match_info['id']))
    return acc if acc and acc.client else None


async def send(request):
    acc = running(request)
    if not acc:
        return fail('not_running', 'аккаунт не подключён')
    data = await request.json()
    ids = await acc.send(data.get('peer'), str(data.get('text', '')), list(data.get('files') or []))
    return ok(ids=ids)


async def resolve(request):
    acc = running(request)
    if not acc:
        return fail('not_running', 'аккаунт не подключён')
    data = await request.json()
    user = await acc.resolve(str(data.get('query', '')))
    if not user:
        return fail('not_found', 'такого человека в Telegram не нашлось: проверьте @имя или номер '
                                 '(номер может быть скрыт его настройками)')
    if user.bot:
        return fail('not_found', 'это бот, а не человек')
    return ok(user=person(user))


async def on_startup(app):
    for name in os.listdir(os.path.join(STATE, 'accounts')):
        if not name.endswith('.json'):
            continue
        aid = int(name[:-5])
        cfg = read_cfg(aid)
        if not cfg or not cfg.get('active'):
            continue
        acc = Account(aid, cfg)
        accounts[aid] = acc
        try:
            await acc.start()
        except Exception as e:
            acc.error = acc.error or str(e)
            log.error('аккаунт %d не подключился: %s', aid, e)
    app['deliver'] = asyncio.create_task(deliver_loop())
    app['cleanup'] = asyncio.create_task(cleanup_loop())


async def on_cleanup(app):
    for acc in list(accounts.values()):
        await acc.stop()


def main():
    app = web.Application(middlewares=[auth], client_max_size=200 * 1024 * 1024)
    app.add_routes([
        web.get('/health', health),
        web.post('/login/start', login_start),
        web.post('/login/code', login_code),
        web.post('/login/password', login_password),
        web.post('/accounts/{id:\\d+}/attach', attach),
        web.post('/accounts/{id:\\d+}/stop', stop),
        web.get('/accounts/{id:\\d+}/status', status),
        web.post('/accounts/{id:\\d+}/send', send),
        web.post('/accounts/{id:\\d+}/resolve', resolve),
    ])
    app.on_startup.append(on_startup)
    app.on_cleanup.append(on_cleanup)
    web.run_app(app, host='0.0.0.0', port=PORT, access_log=None)


if __name__ == '__main__':
    main()

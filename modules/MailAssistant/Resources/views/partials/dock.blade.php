{{--
    Панель ИИ-помощника справа на страницах с ящиками. Ответы берёт из /mail-assistant/dock/* в JSON.

    Разговор — как в мессенджере: лента сверху (старое выше, свежее ниже), поле вопроса и кнопки
    внизу панели. История приходит из базы уже отрисованной, свежие сообщения дописывает скрипт.

    Скрипт намеренно без jQuery: хук layout.body_bottom выводит панель раньше, чем FreeScout
    подключает свои скрипты, и на момент выполнения jQuery ещё не существует.
    Панель открыта уже в разметке — даже если скрипт не выполнится, помощник виден и работает.
--}}
<style>
    /* Ширина — около четверти экрана, но не уже 320 и не шире 460 пикселей: на узком мониторе
       панель не съедает список писем, на широком — не растягивается в пустоту. */
    :root { --ma-w: clamp(320px, 25vw, 460px); }

    /* Место под панель отводят части страницы ПОД шапкой, а не body: иначе шапка FreeScout
       меняла бы ширину при каждом открытии помощника и прыгала бы вёрстка меню. */
    #app > *:not(.navbar) { padding-right: var(--ma-w); box-sizing: border-box; }
    html.ma-dock-closed #app > *:not(.navbar) { padding-right: 0; }
    /* Свёрнутая панель лежит внизу полосой — ширина страницы освобождается. */
    html.ma-dock-closed body { padding-bottom: 54px; }

    #ma-dock { position: fixed; top: var(--ma-top, 50px); right: 0; bottom: 0; z-index: 1035;
               width: var(--ma-w); display: flex; flex-direction: column;
               background: #fff; border-left: 1px solid #d6dde3; border-top: 1px solid #d6dde3;
               box-shadow: -2px 0 8px rgba(0, 0, 0, .08); font-size: 13px; overflow: hidden;
               transition: top .18s ease; }
    /* Сворачивание идёт сверху вниз: верхний край панели уезжает к низу экрана,
       на виду остаётся только её шапка. В свёрнутом виде это единственный след помощника
       на странице, поэтому полоса выше и серо-голубая — иначе её не замечают. */
    html.ma-dock-closed #ma-dock { top: calc(100vh - 46px); border-top: 1px solid #c3d0dd;
                                   box-shadow: 0 -2px 10px rgba(0, 0, 0, .12); }
    html.ma-dock-closed #ma-dock .ma-bar { background: #e3ebf3; border-bottom: 0;
                                           padding: 13px 14px; font-size: 14px; }
    html.ma-dock-closed #ma-dock .ma-bar:hover { background: #d8e3ee; }
    html.ma-dock-closed #ma-dock .ma-bar strong { color: #23282d; }
    html.ma-dock-closed #ma-dock .ma-fold { font-size: 18px !important; color: #4a5a6a; }
    /* Очистка истории в свёрнутом виде ни к чему — там и истории не видно. */
    html.ma-dock-closed #ma-dock-clear { display: none; }
    #ma-dock .ma-hint { display: none; }
    html.ma-dock-closed #ma-dock .ma-hint { display: inline; margin-left: auto; color: #4a5a6a; }
    html.ma-dock-closed #ma-dock .ma-fold { margin-left: 6px; }

    #ma-dock .ma-bar { display: flex; align-items: center; gap: 8px; padding: 9px 12px;
                       border-bottom: 1px solid #eef1f4; flex: 0 0 auto; cursor: pointer;
                       user-select: none; }
    #ma-dock .ma-bar strong { font-weight: 600; }
    #ma-dock .ma-muted { color: #72808e; }
    #ma-dock .ma-bar .ma-where { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    #ma-dock .ma-bar button { border: 0; background: none; color: #72808e; padding: 2px 4px;
                              cursor: pointer; font-size: 12px; }
    #ma-dock .ma-bar button:hover { color: #23282d; }
    #ma-dock .ma-bar button:focus { outline: 2px solid #9ec5fe; outline-offset: 1px; }
    #ma-dock .ma-fold { margin-left: auto; font-size: 16px !important; line-height: 1; }

    /* Лента разговора: прокручивается от старых сообщений вверху к свежим внизу. */
    #ma-dock .ma-log { flex: 1 1 auto; overflow-y: auto; padding: 10px 12px; }
    #ma-dock .ma-empty { color: #72808e; }
    #ma-dock .ma-msg { margin-bottom: 10px; }
    /* Вопрос — светло-серым блоком, ответ — на белом: видно, где чья реплика. */
    #ma-dock .ma-q { background: #f1f3f5; border-radius: 10px; padding: 6px 10px; }
    #ma-dock .ma-q .ma-who { font-weight: 600; }
    #ma-dock .ma-a { border-left: 2px solid #eef1f4; padding-left: 8px; }
    #ma-dock .ma-time { float: right; font-size: 11px; color: #96a2ae; margin-left: 6px; }
    #ma-dock .ma-title { font-weight: 600; margin-bottom: 2px; }
    #ma-dock .ma-note { margin-bottom: 6px; }

    /* Поле вопроса и кнопки — внизу, под разговором. */
    #ma-dock .ma-compose { flex: 0 0 auto; padding: 9px 12px; border-top: 1px solid #eef1f4;
                           display: flex; flex-direction: column; gap: 6px; background: #fff; }
    #ma-dock .ma-actions { display: flex; flex-wrap: wrap; gap: 6px; }
    #ma-dock .ma-actions .btn { flex: 1 1 auto; }
    #ma-dock .checkbox-inline { margin: 0; padding-top: 0; }
    #ma-dock .ma-ask { display: flex; gap: 6px; margin: 0; }
    #ma-dock .ma-ask input { flex: 1; min-width: 0; }
    #ma-dock .ma-foot { font-size: 11px; line-height: 1.35; }

    /* На узком экране панель раскрывается поверх страницы: иначе от списка писем
       ничего не остаётся. */
    @media (max-width: 991px) {
        :root { --ma-w: 100%; }
        #app > *:not(.navbar) { padding-right: 0; }
        #ma-dock { max-width: none; }
    }

    @media print {
        #ma-dock { display: none !important; }
        #app > *:not(.navbar) { padding-right: 0 !important; }
        body { padding-bottom: 0 !important; }
    }
</style>

<div id="ma-dock" data-mailbox-id="{{ $mailbox ? $mailbox->id : '' }}">
    <div class="ma-bar" id="ma-dock-bar" role="button" tabindex="0" aria-expanded="true" aria-controls="ma-dock-log">
        <strong>ИИ-помощник</strong>
        <span class="ma-muted ma-where">{{ $mailbox ? $mailbox->name : 'все ящики' }}</span>
        @if ($enabled)
            <button type="button" id="ma-dock-clear" title="Очистить историю переписки">очистить</button>
        @endif
        {{-- Видно только в свёрнутом виде: подсказка, что полоса разворачивается нажатием. --}}
        <span class="ma-hint">развернуть</span>
        <button type="button" class="ma-fold" id="ma-dock-fold" title="Свернуть помощника"
                aria-label="Свернуть помощника">&#9662;</button>
    </div>

    @if (!$enabled)
        <div class="ma-log">
            <div class="ma-muted">
                Помощник не настроен.
                <a href="{{ route('mailassistant.settings') }}">Открыть настройки модели</a>
            </div>
        </div>
    @else
        <div class="ma-log" id="ma-dock-log">
            <div class="ma-empty" id="ma-dock-empty" @if (count($history)) hidden @endif>
                Здесь будет разговор с помощником: вопросы и ответы сохраняются.
            </div>
            @foreach ($history as $row)
                <div class="ma-msg ma-q">
                    <span class="ma-time">{{ $row->created_at ? substr($row->created_at, 11, 5) : '' }}</span>
                    <span class="ma-who">Вы:</span> {{ $row->prompt }}
                </div>
                <div class="ma-msg ma-a">
                    @if ($row->title)<div class="ma-title">{{ $row->title }}</div>@endif
                    @if ($row->note)<div class="ma-note ma-muted">{{ $row->note }}</div>@endif
                    {{-- html собран на сервере при показе ответа и уже экранирован. --}}
                    <div>{!! $row->html !!}</div>
                </div>
            @endforeach
        </div>

        <div class="ma-compose">
            <div class="ma-actions">
                <button type="button" class="btn btn-default btn-sm" data-ma-action="summary" data-period="day">Сводка за день</button>
                <button type="button" class="btn btn-default btn-sm" data-ma-action="summary" data-period="week">Сводка за неделю</button>
                <button type="button" class="btn btn-default btn-sm" data-ma-action="attention">Стоит открыть</button>
            </div>
            @if ($mailbox)
                <label class="checkbox-inline ma-muted"><input type="checkbox" id="ma-dock-all"> по всем ящикам</label>
            @endif
            <form class="ma-ask" id="ma-dock-ask">
                <input type="text" class="form-control input-sm" id="ma-dock-question" maxlength="1000"
                       placeholder="Спросите о переписке">
                <button type="submit" class="btn btn-primary btn-sm">Спросить</button>
            </form>
            <div class="ma-muted ma-foot">
                Видит только доступные вам ящики, ничего не отправляет и не удаляет.
                <a href="{{ route('mailassistant.index') }}">Отдельная страница</a>
            </div>
        </div>
    @endif
</div>

<script {!! \Helper::cspNonceAttr() !!}>
(function () {
    var STATE_KEY = 'ma-dock-collapsed';

    function init() {
        var dock = document.getElementById('ma-dock');
        if (!dock || dock.getAttribute('data-ma-ready')) {
            return;
        }
        dock.setAttribute('data-ma-ready', '1');

        var root = document.documentElement;
        var bar = document.getElementById('ma-dock-bar');
        var fold = document.getElementById('ma-dock-fold');
        var log = document.getElementById('ma-dock-log');
        var empty = document.getElementById('ma-dock-empty');
        var clearBtn = document.getElementById('ma-dock-clear');
        var urls = {
            summary: {!! json_encode(route('mailassistant.dock.summary')) !!},
            ask: {!! json_encode(route('mailassistant.dock.ask')) !!},
            attention: {!! json_encode(route('mailassistant.dock.attention')) !!},
            clear: {!! json_encode(route('mailassistant.dock.clear')) !!}
        };

        // Панель начинается под шапкой FreeScout, а не поверх неё. Шапка прокручивается
        // вместе со страницей, поэтому пересчитываем при прокрутке.
        var placing = false;
        function placeTop() {
            var head = document.querySelector('.navbar-fixed-top') || document.querySelector('.navbar');
            var bottom = head ? head.getBoundingClientRect().bottom : 0;
            root.style.setProperty('--ma-top', Math.max(0, Math.round(bottom)) + 'px');
            placing = false;
        }
        function placeSoon() {
            if (!placing) {
                placing = true;
                window.requestAnimationFrame(placeTop);
            }
        }

        // Выбор помнится в браузере: свернул — остаётся свёрнутым и на других страницах.
        // По умолчанию панель открыта, на узком экране — свёрнута.
        function stored() {
            try {
                var v = window.localStorage.getItem(STATE_KEY);
                if (v === '1') {
                    return true;
                }
                if (v === '0') {
                    return false;
                }
            } catch (e) {
                // Приватный режим или запрет хранилища — берём значение по умолчанию.
            }
            return window.matchMedia('(max-width: 991px)').matches;
        }

        function setCollapsed(collapsed, remember) {
            root.classList.toggle('ma-dock-closed', collapsed);
            bar.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
            fold.innerHTML = collapsed ? '&#9652;' : '&#9662;';
            fold.title = collapsed ? 'Развернуть помощника' : 'Свернуть помощника';
            fold.setAttribute('aria-label', fold.title);
            if (remember !== false) {
                try {
                    window.localStorage.setItem(STATE_KEY, collapsed ? '1' : '0');
                } catch (e) {
                    // Не сохранилось — на работе панели это не сказывается.
                }
            }
            if (!collapsed) {
                toBottom();
            }
        }

        function flip() {
            setCollapsed(!root.classList.contains('ma-dock-closed'));
        }

        // По шапке — сворачивание, но не когда нажали «очистить».
        bar.addEventListener('click', function (e) {
            if (clearBtn && (e.target === clearBtn || clearBtn.contains(e.target))) {
                return;
            }
            flip();
        });
        bar.addEventListener('keydown', function (e) {
            if (e.key === 'Enter' || e.key === ' ') {
                e.preventDefault();
                flip();
            }
        });
        window.addEventListener('resize', placeSoon);
        window.addEventListener('scroll', placeSoon, true);
        placeTop();
        setCollapsed(stored(), false);

        // Выпадающие меню и поиск в шапке раскрываются в ту же сторону, что и панель,
        // и оказались бы под ней. Поэтому на открытие любого из них помощник убирается сам.
        // Выбор пользователя при этом не перезаписываем: свернулось «на время».
        document.addEventListener('click', function (e) {
            if (root.classList.contains('ma-dock-closed') || !e.target.closest) {
                return;
            }
            var hit = e.target.closest('.navbar [data-toggle="dropdown"], .navbar .dropdown-toggle,'
                + ' .navbar [data-toggle="collapse"], .navbar .navbar-toggle, #search-dt');
            if (hit) {
                setCollapsed(true, false);
            }
        }, true);

        // Помощник не настроен — разговора нет, только сворачивание.
        if (!log) {
            return;
        }

        function toBottom() {
            if (log) {
                log.scrollTop = log.scrollHeight;
            }
        }
        toBottom();

        function scopeMailboxId() {
            var all = document.getElementById('ma-dock-all');
            if (all && all.checked) {
                return '';
            }
            return dock.getAttribute('data-mailbox-id') || '';
        }

        function el(tag, cls, text) {
            var node = document.createElement(tag);
            if (cls) {
                node.className = cls;
            }
            if (text) {
                node.textContent = text;
            }
            return node;
        }

        function now() {
            var d = new Date();
            return ('0' + d.getHours()).slice(-2) + ':' + ('0' + d.getMinutes()).slice(-2);
        }

        /** Реплика человека: светлый блок внизу разговора. */
        function addQuestion(text) {
            if (empty) {
                empty.hidden = true;
            }
            var msg = el('div', 'ma-msg ma-q');
            msg.appendChild(el('span', 'ma-time', now()));
            msg.appendChild(el('span', 'ma-who', 'Вы:'));
            msg.appendChild(document.createTextNode(' ' + text));
            log.appendChild(msg);
            toBottom();
        }

        /** Ответ помощника: сначала «думает…», потом на его месте готовый ответ. */
        function addAnswer() {
            var msg = el('div', 'ma-msg ma-a');
            msg.appendChild(el('div', 'ma-muted', 'Помощник думает…'));
            log.appendChild(msg);
            toBottom();

            return msg;
        }

        function ask(url, data, label) {
            addQuestion(label);
            var slot = addAnswer();

            var body = new URLSearchParams();
            var tokenMeta = document.querySelector('meta[name="csrf-token"]');
            body.append('_token', tokenMeta ? tokenMeta.getAttribute('content') : '');
            body.append('mailbox_id', scopeMailboxId());
            Object.keys(data).forEach(function (k) {
                body.append(k, data[k]);
            });

            var ctrl = window.AbortController ? new AbortController() : null;
            var timer = ctrl ? setTimeout(function () { ctrl.abort(); }, 120000) : null;

            fetch(url, {
                method: 'POST',
                body: body,
                credentials: 'same-origin',
                headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                signal: ctrl ? ctrl.signal : undefined
            })
                .then(function (resp) {
                    if (!resp.ok) {
                        throw new Error('код ' + resp.status);
                    }
                    return resp.json();
                })
                .then(function (r) {
                    slot.innerHTML = '';
                    if (r.error) {
                        slot.appendChild(el('div', 'alert alert-danger', r.error));
                        toBottom();
                        return;
                    }
                    if (r.title) {
                        slot.appendChild(el('div', 'ma-title', r.title));
                    }
                    if (r.note) {
                        slot.appendChild(el('div', 'ma-note ma-muted', r.note));
                    }
                    // html собран на сервере и уже экранирован — ссылки на диалоги оставляем рабочими.
                    var content = el('div');
                    content.innerHTML = r.html || '';
                    slot.appendChild(content);
                    toBottom();
                })
                .catch(function (err) {
                    var why = err && err.name === 'AbortError' ? 'слишком долго' : ((err && err.message) || 'нет связи');
                    slot.innerHTML = '';
                    slot.appendChild(el('div', 'alert alert-danger',
                        'Не удалось получить ответ помощника (' + why + ').'));
                    toBottom();
                })
                .then(function () {
                    if (timer) {
                        clearTimeout(timer);
                    }
                });
        }

        dock.addEventListener('click', function (e) {
            var btn = e.target.closest ? e.target.closest('[data-ma-action]') : null;
            if (!btn) {
                return;
            }
            if (btn.getAttribute('data-ma-action') === 'summary') {
                ask(urls.summary, { period: btn.getAttribute('data-period') },
                    btn.getAttribute('data-period') === 'week' ? 'Сводка за неделю' : 'Сводка за день');
            } else {
                ask(urls.attention, {}, 'Стоит открыть');
            }
        });

        document.getElementById('ma-dock-ask').addEventListener('submit', function (e) {
            e.preventDefault();
            var field = document.getElementById('ma-dock-question');
            var question = field.value.trim();
            if (question) {
                ask(urls.ask, { question: question }, question);
                field.value = '';
            }
        });

        // Очистка истории в два нажатия — вместо окна подтверждения, которое
        // в этом интерфейсе выглядит грубее и блокирует страницу.
        if (clearBtn) {
            var armed = false;
            var armedTimer = null;
            clearBtn.addEventListener('click', function () {
                if (!armed) {
                    armed = true;
                    clearBtn.textContent = 'точно?';
                    armedTimer = setTimeout(function () {
                        armed = false;
                        clearBtn.textContent = 'очистить';
                    }, 4000);
                    return;
                }
                clearTimeout(armedTimer);
                armed = false;
                clearBtn.textContent = 'очистить';

                var body = new URLSearchParams();
                var tokenMeta = document.querySelector('meta[name="csrf-token"]');
                body.append('_token', tokenMeta ? tokenMeta.getAttribute('content') : '');
                fetch(urls.clear, {
                    method: 'POST',
                    body: body,
                    credentials: 'same-origin',
                    headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
                }).then(function () {
                    log.innerHTML = '';
                    if (empty) {
                        empty.hidden = false;
                        log.appendChild(empty);
                    }
                });
            });
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
</script>

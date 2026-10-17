@extends('layouts.app')

@section('title', $b->id ? 'Рассылка: '.$b->name : 'Новая рассылка')

{{-- Порядок важен: из двух одноимённых секций позже объявленная встаёт раньше.
     Перевод редактора должен загрузиться после самого редактора — поэтому он объявлен до partials/editor. --}}
@section('javascripts')
    @parent
    <script src="{{ asset('js/summernote/lang/summernote-ru-RU.js') }}" {!! \Helper::cspNonceAttr() !!}></script>
@endsection

@include('partials/editor')

@section('stylesheets')
    @parent
    <style>
        .bc-format { margin-bottom: 8px; }
        .bc-mono { font-family: Consolas, Menlo, monospace; font-size: 12px; }
        .bc-frame { width: 100%; height: 520px; border: 1px solid #e3e8eb; border-radius: 6px; margin-top: 8px; background: #f4f6f8; }
        .bc-files { list-style: none; padding: 0; margin: 0 0 6px; }
        .bc-files li { padding: 3px 0; }
        #bc-email .note-editor { margin-bottom: 4px; }
        #bc-email .note-editor .note-editable { font-family: Arial, Helvetica, sans-serif; font-size: 15px; line-height: 1.55; color: #2a3b47; }
        #bc-email .note-editable img { max-width: 100%; height: auto; }
    </style>
@endsection

@section('content')
<div class="bc-wrap">
    @component('broadcasts::partials.head', ['tab' => 'broadcasts'])
    @endcomponent

    @if ($errors->any())
        <div class="alert alert-danger">
            @foreach ($errors->all() as $error)<div>{{ $error }}</div>@endforeach
        </div>
    @endif

    <form method="POST" action="{{ $b->id ? route('broadcasts.update', ['id' => $b->id]) : route('broadcasts.store') }}" enctype="multipart/form-data">
        {{ csrf_field() }}

        <div class="bc-card">
            <h3>{{ $b->id ? 'Рассылка' : 'Новая рассылка' }}</h3>
            <div class="row">
                <div class="col-sm-6 form-group">
                    <label>Название — для себя</label>
                    <input class="form-control" name="name" maxlength="191" required value="{{ old('name', $b->name) }}" placeholder="Например: Набор в октябре">
                </div>
                <div class="col-sm-6 form-group">
                    <label>Кому — список получателей</label>
                    <select class="form-control" name="list_id" required>
                        <option value="">— выберите —</option>
                        @foreach ($lists as $l)
                            <option value="{{ $l->id }}" @if ((int) old('list_id', $b->list_id) === (int) $l->id) selected @endif>{{ $l->name }}</option>
                        @endforeach
                    </select>
                    <p class="help-block"><a href="{{ route('broadcasts.lists') }}">Списки получателей</a></p>
                </div>
            </div>
            <div class="bc-note">
                В тексте можно писать <span class="bc-code">{имя}</span> — подставится имя получателя
                («Здравствуйте, {имя}!» без имени станет «Здравствуйте!»), и
                <span class="bc-code">{ссылка_на_бота}</span> — личная ссылка на Telegram-бота:
                человек нажимает «Запустить», и бот может писать ему первым.
            </div>
        </div>

        <div class="bc-card">
            <div class="checkbox" style="margin-top:0">
                <label><input type="checkbox" name="send_email" value="1" data-toggle-part="bc-email" @if (old('send_email', $b->send_email)) checked @endif> <strong>Письмо на почту</strong></label>
            </div>
            <div id="bc-email">
                <div class="row">
                    <div class="col-sm-6 form-group">
                        <label>С какого ящика</label>
                        <select class="form-control" name="mailbox_id">
                            <option value="">— выберите —</option>
                            @foreach ($mailboxes as $m)
                                <option value="{{ $m->id }}" @if ((int) old('mailbox_id', $b->mailbox_id) === (int) $m->id) selected @endif>{{ $m->name }} ({{ $m->email }})</option>
                            @endforeach
                        </select>
                        <p class="help-block">Ответы получателей придут в этот ящик.</p>
                    </div>
                    <div class="col-sm-6 form-group">
                        <label>Писем в минуту</label>
                        <input class="form-control" type="number" name="email_rate" min="1" max="120" value="{{ old('email_rate', $b->email_rate) }}">
                        <p class="help-block">Почта хостинга ограничивает отправку в час: при превышении письма перестают уходить. 10 в минуту — 600 в час.</p>
                    </div>
                </div>
                <div class="form-group">
                    <label>Тема</label>
                    <input class="form-control" name="subject" maxlength="255" value="{{ old('subject', $b->subject) }}">
                </div>
                @php
                    $bcFormat = old('email_format', $b->email_format ?? 'html') === 'raw' ? 'raw' : 'html';
                @endphp
                <div class="form-group">
                    <label>Письмо</label>
                    <div class="bc-format">
                        <label class="radio-inline"><input type="radio" name="email_format" value="html" @if ($bcFormat === 'html') checked @endif> Редактор</label>
                        <label class="radio-inline"><input type="radio" name="email_format" value="raw" @if ($bcFormat === 'raw') checked @endif> Готовый HTML-код</label>
                    </div>
                    <div id="bc-editor-wrap">
                        <textarea id="email_body" name="email_body">{{ old('email_body', $bcFormat === 'html' ? $b->email_body : '') }}</textarea>
                        <div class="text-danger" id="bc-editor-error" style="display:none"></div>
                        <p class="help-block">
                            Заголовки, жирный, цвет, списки, ссылки, таблицы. «Картинка» — с компьютера, из буфера обмена или по адресу.
                            «Кнопка» — заметная кнопка-ссылка. «{имя}» и «Ссылка на бота» — подстановки для каждого получателя.
                            <span class="bc-code">&lt;/&gt;</span> — правка HTML-кода. Внизу письма сама добавится ссылка «Отписаться».
                        </p>
                    </div>
                    <div id="bc-raw-wrap">
                        <textarea class="form-control bc-mono" id="email_raw" name="email_raw" rows="14" placeholder="<!DOCTYPE html>&#10;<html>…</html>">{{ old('email_raw', $bcFormat === 'raw' ? $b->email_body : '') }}</textarea>
                        <div class="bc-actions" style="margin-top:6px">
                            <label class="btn btn-default btn-sm" style="margin:0">Загрузить HTML-файл<input type="file" id="bc-raw-file" accept=".html,.htm,text/html" style="display:none"></label>
                            <span class="bc-muted">Письмо, свёрстанное в другом сервисе, — кодом целиком. Картинки в нём должны быть ссылками https://…; подстановки {имя} и {ссылка_на_бота} работают и здесь.</span>
                        </div>
                        <iframe id="bc-raw-preview" class="bc-frame" sandbox="" title="Как будет выглядеть письмо"></iframe>
                    </div>
                </div>
                <div class="form-group">
                    <label>Вложения</label>
                    @if (count($files))
                        <ul class="bc-files">
                            @foreach ($files as $i => $f)
                                <li>
                                    <a href="{{ route('broadcasts.file', ['id' => $b->id, 'n' => $i]) }}">{{ $f['name'] }}</a>
                                    <span class="bc-muted">{{ round(($f['size'] ?? 0) / 1024) }} КБ</span>
                                    <label style="font-weight:normal;margin-left:8px"><input type="checkbox" name="email_files_remove[]" value="{{ $i }}"> убрать</label>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                    <input type="file" name="email_files[]" multiple>
                    <p class="help-block">До 5 файлов, каждый до 10 МБ. Файл уходит с каждым письмом — крупные вложения лучше заменить ссылкой.</p>
                </div>
            </div>
        </div>

        <div class="bc-card">
            <div class="checkbox" style="margin-top:0">
                <label><input type="checkbox" name="send_telegram" value="1" data-toggle-part="bc-tg" @if (old('send_telegram', $b->send_telegram)) checked @endif> <strong>Сообщение в Telegram</strong></label>
            </div>
            <div class="form-group">
                <label>От кого: бот или личный аккаунт</label>
                <select class="form-control" name="account_id" id="bc-account" style="max-width:420px">
                    <option value="">— выберите —</option>
                    @foreach ($accounts as $a)
                        <option value="{{ $a->id }}" data-starts="{{ in_array((int) $a->id, $starters, true) ? 1 : 0 }}" @if ((int) old('account_id', $b->account_id) === (int) $a->id) selected @endif>{{ $a->name }} — {{ in_array((int) $a->id, $starters, true) ? 'личный аккаунт' : 'бот' }}</option>
                    @endforeach
                </select>
                <p class="help-block" data-for="bot">
                    Бот пишет только тем, кто ему уже писал: первым бот написать не может — так устроен Telegram.
                    Остальных пригласите ссылкой <span class="bc-code">{ссылка_на_бота}</span> в письме. Бот нужен и для этой ссылки.
                </p>
                <p class="help-block" data-for="user" style="display:none">
                    Личный аккаунт пишет и тем, кто ему не писал, — по @имени или номеру телефона из списка.
                    Медленно, по {{ class_exists(\Modules\Telegram\Services\TelegramUserDriver::class) ? \Modules\Telegram\Services\TelegramUserDriver::NEW_CHATS_PER_MINUTE : 2 }} сообщения в минуту с паузами:
                    личный аккаунт, который быстро пишет многим незнакомым, Telegram блокирует как спам.
                    Если Telegram всё же ограничит отправку, рассылка остановится сама — продолжите позже.
                </p>
            </div>
            <div id="bc-tg">
                <div class="form-group">
                    <label>Текст сообщения</label>
                    <textarea class="form-control" name="telegram_body" rows="7" maxlength="3800">{{ old('telegram_body', $b->telegram_body) }}</textarea>
                    <p class="help-block">Сообщение ляжет в чат с человеком в «Мессенджерах» — его ответ придёт туда же, с контекстом.</p>
                </div>
                <div class="form-group">
                    <label>Картинка</label>
                    @if (!empty($b->telegram_image))
                        <div class="bc-actions" style="margin-bottom:6px">
                            <img src="{{ route('broadcasts.image', ['id' => $b->id]) }}" alt="" style="max-width:160px;max-height:120px;border-radius:8px;border:1px solid #e3e8eb">
                            <label style="font-weight:normal"><input type="checkbox" name="telegram_image_remove" value="1"> убрать картинку</label>
                        </div>
                    @endif
                    <input type="file" name="telegram_image" id="bc-image" accept="image/jpeg,image/png,image/webp,image/gif">
                    <img id="bc-image-preview" alt="" style="display:none;max-width:160px;max-height:120px;border-radius:8px;margin-top:6px">
                    <p id="bc-image-warn" class="text-danger" style="display:none;margin-top:6px">Картинка больше 10 МБ — Telegram не примет её как фото. Уменьшите её и выберите снова.</p>
                    <p class="help-block">
                        JPG, PNG или WEBP до 10 МБ. С текстом до 1024 знаков картинка и текст уйдут одним сообщением —
                        фото с подписью; длиннее — фото, а следом текст. Можно и одну картинку без текста.
                    </p>
                </div>
                <div class="checkbox">
                    <label><input type="checkbox" name="telegram_stop_hint" value="1" @if (old('telegram_stop_hint', $b->telegram_stop_hint)) checked @endif>
                        Добавить строку «Чтобы не получать рассылки, отправьте /stop»</label>
                </div>
            </div>
        </div>

        <div class="bc-actions">
            <button type="submit" class="btn btn-primary">Сохранить и проверить, кому уйдёт</button>
            <a href="{{ $b->id ? route('broadcasts.show', ['id' => $b->id]) : route('broadcasts.index') }}" class="btn btn-link">Отмена</a>
        </div>
    </form>
</div>

<div class="modal fade" id="bc-btn-modal" tabindex="-1" role="dialog">
    <div class="modal-dialog modal-sm" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <button type="button" class="close" data-dismiss="modal" aria-label="Закрыть">&times;</button>
                <h4 class="modal-title">Кнопка-ссылка</h4>
            </div>
            <div class="modal-body">
                <div class="form-group">
                    <label>Надпись</label>
                    <input class="form-control" id="bc-btn-text" placeholder="Записаться">
                </div>
                <div class="form-group">
                    <label>Адрес</label>
                    <input class="form-control" id="bc-btn-url" placeholder="https://… или {ссылка_на_бота}">
                </div>
                <div class="form-group" style="margin-bottom:0">
                    <label>Цвет</label>
                    <input type="color" id="bc-btn-color" value="#2f6db5" style="width:60px;height:32px;padding:0;border:0">
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-default" data-dismiss="modal">Отмена</button>
                <button type="button" class="btn btn-primary" id="bc-btn-insert">Вставить</button>
            </div>
        </div>
    </div>
</div>

<script {!! \Helper::cspNonceAttr() !!}>
    // Пояснение под выбором «от кого»: бот и личный аккаунт пишут по-разному.
    var accSel = document.getElementById('bc-account');
    if (accSel) {
        var syncAcc = function () {
            var opt = accSel.options[accSel.selectedIndex];
            var user = opt && opt.getAttribute('data-starts') === '1';
            document.querySelector('[data-for="bot"]').style.display = user ? 'none' : '';
            document.querySelector('[data-for="user"]').style.display = user ? '' : 'none';
        };
        accSel.addEventListener('change', syncAcc);
        syncAcc();
    }

    // Редактор или готовый HTML: видна одна часть, вторая уходит пустой.
    var fmtSync = function () {
        var raw = document.querySelector('input[name="email_format"][value="raw"]').checked;
        document.getElementById('bc-editor-wrap').style.display = raw ? 'none' : '';
        document.getElementById('bc-raw-wrap').style.display = raw ? '' : 'none';
    };
    document.querySelectorAll('input[name="email_format"]').forEach(function (r) { r.addEventListener('change', fmtSync); });
    fmtSync();

    // Готовый HTML: предпросмотр в рамке без скриптов, файл — прямо в поле.
    var raw = document.getElementById('email_raw'), rawFrame = document.getElementById('bc-raw-preview'), rawTimer = null;
    var rawPreview = function () { rawFrame.srcdoc = raw.value || '<p style="font-family:Arial;color:#8a96a0;padding:20px">Здесь появится письмо</p>'; };
    raw.addEventListener('input', function () { clearTimeout(rawTimer); rawTimer = setTimeout(rawPreview, 400); });
    rawPreview();
    document.getElementById('bc-raw-file').addEventListener('change', function () {
        var f = this.files && this.files[0];
        if (!f) { return; }
        var reader = new FileReader();
        reader.onload = function () { raw.value = reader.result; rawPreview(); };
        reader.readAsText(f);
    });

    // Предпросмотр выбранной картинки до сохранения.
    var imgInput = document.getElementById('bc-image');
    if (imgInput) {
        imgInput.addEventListener('change', function () {
            var prev = document.getElementById('bc-image-preview');
            var f = imgInput.files && imgInput.files[0];
            var warn = document.getElementById('bc-image-warn');
            warn.style.display = 'none';
            if (f && f.size > 10 * 1024 * 1024) {
                warn.style.display = 'block';
                imgInput.value = '';
            }
            f = imgInput.files && imgInput.files[0];
            prev.style.display = 'none';
            if (f) {
                // Через FileReader, а не ссылку blob: такая ссылка открывается не во всех браузерах.
                var reader = new FileReader();
                reader.onload = function () { prev.src = reader.result; prev.style.display = 'block'; };
                reader.readAsDataURL(f);
            }
        });
    }

    // Части формы показываются, только когда отмечен их канал.
    document.querySelectorAll('[data-toggle-part]').forEach(function (box) {
        var part = document.getElementById(box.getAttribute('data-toggle-part'));
        var sync = function () { part.style.display = box.checked ? '' : 'none'; };
        box.addEventListener('change', sync);
        sync();
    });
</script>
@endsection

@section('javascript')
    @parent
    (function () {
        var $body = $('#email_body');
        var IMG_URL = @json(route('broadcasts.images'));
        var token = $('meta[name="csrf-token"]').attr('content');
        var errBox = $('#bc-editor-error');
        var ui = $.summernote.ui;
        var btnContext = null;

        var insertVar = function (label, value, tip) {
            return function (context) {
                return ui.button({ contents: label, tooltip: tip, click: function () { context.invoke('editor.insertText', value); } }).render();
            };
        };
        var buttonBtn = function (context) {
            return ui.button({
                contents: '<i class="glyphicon glyphicon-hand-up"></i> Кнопка',
                tooltip: 'Кнопка-ссылка',
                click: function () {
                    context.invoke('editor.saveRange');
                    btnContext = context;
                    $('#bc-btn-text').val(''); $('#bc-btn-url').val('');
                    $('#bc-btn-modal').modal('show');
                }
            }).render();
        };
        $('#bc-btn-insert').on('click', function () {
            var text = $.trim($('#bc-btn-text').val()), url = $.trim($('#bc-btn-url').val());
            if (!text || !url || !btnContext) { return; }
            var color = $('#bc-btn-color').val() || '#2f6db5';
            var a = $('<a>').attr('href', url).text(text).attr('style',
                'display:inline-block;padding:12px 24px;background:' + color + ';color:#ffffff;text-decoration:none;border-radius:6px;font-weight:bold;font-family:Arial,Helvetica,sans-serif');
            $('#bc-btn-modal').modal('hide');
            btnContext.invoke('editor.restoreRange');
            btnContext.invoke('editor.pasteHTML', '<p>' + a.prop('outerHTML') + '</p><p><br></p>');
        });

        var upload = function (file) {
            errBox.hide();
            var fd = new FormData();
            fd.append('image', file);
            fetch(IMG_URL, { method: 'POST', body: fd, credentials: 'same-origin',
                             headers: { 'X-CSRF-TOKEN': token, 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
                .then(function (r) { return r.json().catch(function () { return {}; }).then(function (d) { return { ok: r.ok, d: d }; }); })
                .then(function (x) {
                    if (x.ok && x.d.url) {
                        $body.summernote('insertImage', x.d.url, function ($img) { $img.attr('alt', ''); $img.css('max-width', '100%'); });
                    } else {
                        var msg = x.d.error || (x.d.errors ? x.d.errors[Object.keys(x.d.errors)[0]][0] : '') || 'Картинка не загрузилась';
                        errBox.text(msg).show();
                    }
                })
                .catch(function () { errBox.text('Картинка не загрузилась — нет связи с сервером').show(); });
        };

        $body.summernote({
            lang: $.summernote.lang['ru-RU'] ? 'ru-RU' : 'en-US',
            minHeight: 280,
            dialogsInBody: true,
            followingToolbar: false,
            styleTags: ['p', 'h1', 'h2', 'h3', 'blockquote'],
            toolbar: [
                ['style', ['style']],
                ['font', ['bold', 'italic', 'underline', 'strikethrough', 'clear']],
                ['color', ['color']],
                ['para', ['ul', 'ol', 'paragraph']],
                ['insert', ['link', 'picture', 'bcbutton', 'table', 'hr']],
                ['vars', ['bcname', 'bclink']],
                ['view', ['codeview', 'fullscreen', 'undo', 'redo']]
            ],
            buttons: {
                bcbutton: buttonBtn,
                bcname: insertVar('{имя}', '{имя}', 'Имя получателя'),
                bclink: insertVar('Ссылка на бота', '{ссылка_на_бота}', 'Личная ссылка на Telegram-бота')
            },
            callbacks: {
                onImageUpload: function (files) {
                    for (var i = 0; i < files.length; i++) { upload(files[i]); }
                }
            }
        });
        if (typeof fsFixEditorCodeSaving === 'function') { fsFixEditorCodeSaving($body); }

        // В поле формы — то, что сейчас в редакторе, в том числе из режима правки кода.
        $body.closest('form').on('submit', function () {
            if ($('input[name="email_format"][value="html"]').is(':checked')) {
                $body.val($body.summernote('code'));
            }
        });
    })();
@endsection

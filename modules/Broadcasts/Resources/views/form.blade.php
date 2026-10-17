@extends('layouts.app')

@section('title', $b->id ? 'Рассылка: '.$b->name : 'Новая рассылка')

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
                <div class="form-group">
                    <label>Текст письма</label>
                    <textarea class="form-control" name="email_body" rows="10">{{ old('email_body', $b->email_body) }}</textarea>
                    <p class="help-block">Пустая строка — новый абзац, ссылки станут кликабельными. Внизу письма сама добавится ссылка «Отписаться».</p>
                </div>
            </div>
        </div>

        <div class="bc-card">
            <div class="checkbox" style="margin-top:0">
                <label><input type="checkbox" name="send_telegram" value="1" data-toggle-part="bc-tg" @if (old('send_telegram', $b->send_telegram)) checked @endif> <strong>Сообщение в Telegram</strong></label>
            </div>
            <div class="form-group">
                <label>Бот</label>
                <select class="form-control" name="account_id" style="max-width:420px">
                    <option value="">— выберите —</option>
                    @foreach ($accounts as $a)
                        <option value="{{ $a->id }}" @if ((int) old('account_id', $b->account_id) === (int) $a->id) selected @endif>{{ $a->name }}</option>
                    @endforeach
                </select>
                <p class="help-block">
                    Сообщение уйдёт тем, кто уже писал этому боту: первым бот написать не может — так устроен Telegram.
                    Остальных пригласите ссылкой <span class="bc-code">{ссылка_на_бота}</span> в письме. Бот нужен и для этой ссылки.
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

<script {!! \Helper::cspNonceAttr() !!}>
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

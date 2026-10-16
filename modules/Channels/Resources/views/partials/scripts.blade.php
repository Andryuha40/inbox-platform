{{--
    Доработки интерфейса для переписки с мессенджерами.

    Без jQuery на верхнем уровне: хук layout.body_bottom выводит скрипт раньше, чем ядро
    подключает свои библиотеки. Обработчики висят на документе и обращаются к jQuery
    только в момент нажатия, когда он уже загружен.
--}}
@php
    $chIsChat = false;        // диалог-чат вообще
    $chChannelChat = false;   // чат из подключённого мессенджера
    try {
        if (\Route::currentRouteName() === 'conversations.view') {
            $chConv = \App\Conversation::find((int) request()->route('id'));
            $chIsChat = $chConv && $chConv->isChat();
            // Ответ одним файлом разрешаем только в диалоге из мессенджера: у письма без
            // текста нет смысла, и ядро не зря требует его заполнить.
            $chChannelChat = $chIsChat && (int) $chConv->channel > 0;
        }
    } catch (\Throwable $e) {
        \Log::error('[channels] признак диалога-чата: '.$e->getMessage());
    }
@endphp
<script {!! \Helper::cspNonceAttr() !!}>
(function () {
    var IS_CHAT = {{ $chIsChat ? 'true' : 'false' }};
    var CHANNEL_CHAT = {{ $chChannelChat ? 'true' : 'false' }};

    // 0. Новое сообщение в открытом чате подгружается само.
    //
    // Ядро так и задумано: для диалога-чата оно через 3 секунды само раскрывает
    // «Читать новое сообщение». Но проверку «это чат?» оно делает по классу
    // conv-type-chat, а выводит класс переведённым — при русском интерфейсе это
    // conv-type-Чат. Ошибка ядра: на любом языке, кроме английского, чат не узнаётся,
    // и новое сообщение ждёт ручного нажатия. Возвращаем ядру класс, который оно ищет.
    // Скрипт стоит в конце страницы, так что разметка диалога к этому моменту готова.
    if (IS_CHAT) {
        var layout = document.getElementById('conv-layout');
        if (layout) {
            layout.classList.add('conv-type-chat');
        }
    }

    // Картинка-вложение внутри текста сообщения. Цепляемся за место и адрес, а не за
    // класс: при показе ядро вычищает из текста сообщения атрибуты class и style.
    function isPhoto(el) {
        return el && el.tagName === 'IMG'
            && (el.getAttribute('src') || '').indexOf('/storage/attachment/') !== -1
            && el.closest && el.closest('.thread-content');
    }

    // 1. Миниатюра разворачивается по нажатию — по месту, без всплывающего окна.
    document.addEventListener('click', function (e) {
        if (!isPhoto(e.target)) {
            return;
        }
        // Картинка может быть обёрнута в ссылку на файл: тогда браузер ушёл бы её
        // скачивать вместо разворота.
        e.preventDefault();
        e.target.classList.toggle('ch-photo-open');
    });

    // 2. Ответ в чат одним файлом, без текста.
    //
    // Ядро требует непустой текст ответа и перед проверкой вычищает из него теги
    // и неразрывные пробелы — файл без подписи не уходит. В мессенджере же снимок без
    // подписи — обычное дело.
    //
    // Перехватывать отправку бесполезно: в режиме чата ответ уходит по Enter, ядро
    // вызывает кнопку программно и проверяет текст раньше, чем сработал бы перехват.
    // Поэтому следим за самим ответом: как только прикреплён файл, а текста нет,
    // кладём в редактор невидимый символ нулевой ширины. Ядро его не вычищает —
    // проверка проходит при любом способе отправки, а отправитель в мессенджер символ
    // отбрасывает, и уходит только файл. Файл убрали — символ тоже убираем.
    if (CHANNEL_CHAT) {
        var ZERO_WIDTH = '<p>​</p>';

        var visibleText = function (code) {
            // Та же очистка, что у ядра перед проверкой, плюс наш символ.
            return String(code || '')
                .replace(/<(?!img\b)[^>]+>/gi, '')
                .replace(/&nbsp;/gi, '')
                .replace(/​/g, '')
                .trim();
        };

        var syncEmptyReply = function () {
            if (!window.jQuery || !window.jQuery.fn || !window.jQuery.fn.summernote) {
                return;
            }
            var $body = window.jQuery('#body');
            var form = document.querySelector('.form-reply');
            if (!$body.length || !form || !$body.data('summernote')) {
                return;
            }
            var code = String($body.summernote('code') || '');
            if (visibleText(code) !== '') {
                return;   // человек пишет сам — не вмешиваемся
            }
            var hasFiles = !!form.querySelector('input[name="attachments[]"]');
            var hasMark = code.indexOf('​') !== -1;
            if (hasFiles && !hasMark) {
                $body.summernote('code', ZERO_WIDTH);
                $body.val(ZERO_WIDTH);
            } else if (!hasFiles && hasMark) {
                $body.summernote('code', '');
                $body.val('');
            }
        };

        var replyForm = document.querySelector('.form-reply');
        if (replyForm && window.MutationObserver) {
            // Ядро добавляет скрытое поле attachments[] в форму, когда файл загрузился.
            new MutationObserver(syncEmptyReply).observe(replyForm, { childList: true, subtree: true });
        }
    }
})();
</script>

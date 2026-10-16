{{--
    Небольшие доработки интерфейса для диалогов из мессенджеров.

    Без jQuery: скрипт выводится хуком layout.body_bottom раньше, чем ядро подключает
    свои библиотеки, и на момент выполнения jQuery ещё не существует.
--}}
<script {!! \Helper::cspNonceAttr() !!}>
(function () {
    function init() {
        // 1. Картинка из чата: миниатюра, по нажатию разворачивается по месту.
        //    Обработчик вешаем на всю страницу: сообщения подгружаются и после загрузки.
        document.addEventListener('click', function (e) {
            var img = e.target;
            if (!img || img.tagName !== 'IMG' || !img.classList.contains('ch-photo')) {
                return;
            }
            e.preventDefault();
            img.classList.toggle('ch-photo-open');
        });

        // 2. Ответ одним файлом или одним смайликом.
        //    Ядро требует непустой текст ответа — для письма это разумно, для чата нет:
        //    в мессенджере снимок отправляют без подписи. Если текста нет, а вложение есть,
        //    подставляем неразрывный пробел: проверка проходит, а в мессенджер уходит
        //    только файл — пустой текст драйвер не отправляет.
        document.addEventListener('submit', function (e) {
            var form = e.target;
            if (!form || !form.querySelector) {
                return;
            }
            var body = form.querySelector('[name="body"]');
            if (!body) {
                return;
            }
            var text = (body.value || '').replace(/<[^>]*>/g, '').replace(/&nbsp;| /g, '').trim();
            if (text !== '') {
                return;
            }
            // Вложения добавлены? Ядро кладёт их идентификаторы в скрытые поля.
            var hasFiles = form.querySelector('[name="attachments[]"], [name="attachments_all[]"]');
            if (hasFiles) {
                body.value = '&nbsp;';
            }
        }, true);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
</script>

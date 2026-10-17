{{-- Редактор письма в окне ответа и «Новом письме»: к штатным кнопкам — заголовки, цвет,
     выравнивание, таблица и линия. В чатах мессенджеров редактор остаётся простым:
     мессенджер не покажет оформление. --}}
if (typeof fsAddFilter === 'function') {
    fsAddFilter('conversation.editor_toolbar', function (toolbar) {
        if (typeof convIsChat === 'function' && convIsChat()) {
            return toolbar;
        }
        var out = [];
        for (var i = 0; i < toolbar.length; i++) {
            out.push(toolbar[i]);
            if (toolbar[i][0] === 'style') {
                out.push(['bc-format', ['style', 'color', 'paragraph', 'table', 'hr']]);
            }
        }
        return out;
    });
}

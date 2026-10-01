@php
    use Modules\Brand\Services\Branding;
    $values = Branding::all();
    $images = [
        'logo_navbar' => ['Логотип в шапке', 'Светлый знак на тёмной полосе. Высота отображения — 24 точки, удобный размер файла — около 200×48.'],
        'logo_login'  => ['Логотип на странице входа', 'Показывается над формой входа. Удобный размер — около 320×80.'],
        'favicon'     => ['Значок вкладки браузера', 'Квадратный, 64×64 или 128×128. Браузеры держат значок в кэше долго — он обновится не сразу.'],
    ];
@endphp

<form method="POST" action="{{ route('brand.settings.save') }}" enctype="multipart/form-data" class="form-horizontal">
    {{ csrf_field() }}

    <div class="form-group">
        <label class="col-sm-3 control-label">Название</label>
        <div class="col-sm-6">
            <input type="text" class="form-control" name="company" maxlength="100" value="{{ $values['company'] }}">
            <p class="help-block">Видно во вкладке браузера и в подвале. Если оставить пустым, возьмётся название компании из общих настроек.</p>
        </div>
    </div>

    <div class="form-group">
        <label class="col-sm-3 control-label">Подпись в подвале</label>
        <div class="col-sm-6">
            <input type="text" class="form-control" name="footer_text" maxlength="200" value="{{ $values['footer_text'] }}">
            <p class="help-block">Пусто — в подвале будет просто название.</p>
        </div>
    </div>

    @foreach ([
        'color_header' => ['Цвет полосы меню', 'Верхняя полоса с логотипом и разделами.'],
        'color_accent' => ['Основной цвет', 'Кнопки действия и выделение.'],
        'color_link'   => ['Цвет ссылок', 'Ссылки и текстовые кнопки.'],
    ] as $field => $info)
        <div class="form-group">
            <label class="col-sm-3 control-label">{{ $info[0] }}</label>
            <div class="col-sm-6">
                <div class="brand-color">
                    <input type="color" name="{{ $field }}" value="{{ $values[$field] }}"
                           oninput="this.nextElementSibling.value = this.value">
                    <input type="text" class="form-control" value="{{ $values[$field] }}" readonly tabindex="-1">
                </div>
                <p class="help-block">{{ $info[1] }}</p>
            </div>
        </div>
    @endforeach

    @foreach ($images as $field => $info)
        <div class="form-group">
            <label class="col-sm-3 control-label">{{ $info[0] }}</label>
            <div class="col-sm-6">
                <p class="brand-preview @if ($field === 'logo_navbar') brand-preview-dark @endif">
                    <img src="{{ Branding::image($field) }}" alt="">
                </p>
                <input type="file" name="{{ $field }}" accept=".png,.jpg,.jpeg,.webp,.gif,.ico">
                <p class="help-block">
                    {{ $info[1] }} Форматы: png, jpg, webp, gif, ico. Не больше 1 МБ.
                    @if (Branding::uploadExists($values[$field]))
                        <label class="checkbox-inline"><input type="checkbox" name="drop_{{ $field }}" value="1"> вернуть встроенный</label>
                    @endif
                </p>
            </div>
        </div>
    @endforeach

    <div class="form-group">
        <div class="col-sm-6 col-sm-offset-3">
            <button type="submit" class="btn btn-primary">Сохранить</button>
        </div>
    </div>
</form>

{{-- Отдельной формой: вложенные формы в HTML недопустимы. --}}
<form method="POST" action="{{ route('brand.settings.reset') }}" class="form-horizontal">
    {{ csrf_field() }}
    <div class="form-group">
        <div class="col-sm-6 col-sm-offset-3">
            <button type="submit" class="btn btn-link brand-reset">Вернуть вид по умолчанию</button>
            <p class="help-block">Сбрасывает название, цвета и загруженные картинки.</p>
        </div>
    </div>
</form>

<style>
    .brand-color { display: flex; align-items: center; gap: 8px; }
    .brand-color input[type="color"] { width: 46px; height: 34px; padding: 2px; border: 1px solid #ccd3da; border-radius: 3px; background: #fff; }
    .brand-color input[type="text"] { width: 110px; }
    .brand-preview { margin-bottom: 6px; padding: 8px; border: 1px solid #e3e8eb; border-radius: 3px; display: inline-block; }
    .brand-preview-dark { background: var(--brand-header, #1f2933); }
    .brand-preview img { max-height: 48px; max-width: 260px; }
    .brand-reset { padding-left: 0; color: #b94a48; }
</style>

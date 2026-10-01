@extends('layouts.app')

@section('title', 'ИИ-помощник — настройки модели')

@section('content')
<div class="container">
    <div class="flexy-container">
        <div class="flexy-item">
            <span class="heading">Настройки модели</span>
        </div>
        <div class="flexy-item margin-left">
            <a href="{{ route('mailassistant.index') }}" class="btn btn-bordered">К помощнику</a>
        </div>
        <div class="flexy-block"></div>
    </div>

    <form method="POST" action="{{ route('mailassistant.settings.save') }}" class="form-horizontal margin-top" autocomplete="off">
        {{ csrf_field() }}

        <div class="form-group">
            <label class="col-sm-3 control-label">Помощник</label>
            <div class="col-sm-6">
                <div class="checkbox">
                    <label>
                        <input type="checkbox" name="enabled" value="1" @if ($values['enabled'] === '1') checked @endif>
                        Включён: разбирать новые письма и отвечать на вопросы
                    </label>
                </div>
            </div>
        </div>

        <div class="form-group">
            <label class="col-sm-3 control-label">Провайдер</label>
            <div class="col-sm-6">
                <select name="provider" id="ma-provider" class="form-control">
                    @foreach ($presets as $code => $p)
                        <option value="{{ $code }}" @if ($values['provider'] === $code) selected @endif>{{ $p['label'] }}</option>
                    @endforeach
                </select>
                <p class="help-block">
                    При смене провайдера поля ниже заполнятся его значениями.
                    Ключ API у каждого провайдера свой — не забудьте ввести новый.
                </p>
            </div>
        </div>

        <div class="form-group">
            <label class="col-sm-3 control-label">Адрес API</label>
            <div class="col-sm-6">
                <input type="text" name="base_url" id="ma-base_url" class="form-control" value="{{ $values['base_url'] }}">
            </div>
        </div>

        <div class="form-group">
            <label class="col-sm-3 control-label">Модель</label>
            <div class="col-sm-6">
                <input type="text" name="model" id="ma-model" class="form-control" value="{{ $values['model'] }}">
                <p class="help-block">
                    OpenAI — например <code>gpt-4.1</code>.
                    Яндекс — <code>gpt://ID_каталога/yandexgpt/rc</code>.
                </p>
            </div>
        </div>

        <div class="form-group">
            <label class="col-sm-3 control-label">Ключ API</label>
            <div class="col-sm-6">
                <input type="password" name="api_key" class="form-control" value="" autocomplete="new-password"
                       placeholder="{{ $hasKey ? 'Ключ сохранён — оставьте пустым, чтобы не менять' : 'Вставьте ключ' }}">
                @if ($hasKey)
                    <div class="checkbox">
                        <label><input type="checkbox" name="clear_key" value="1"> Удалить сохранённый ключ</label>
                    </div>
                @endif
                <p class="help-block">
                    Хранится зашифрованным, как пароли почтовых ящиков, и обратно на страницу не выводится.
                </p>
            </div>
        </div>

        <div class="form-group">
            <label class="col-sm-3 control-label">ID каталога</label>
            <div class="col-sm-6">
                <input type="text" name="project" id="ma-project" class="form-control" value="{{ $values['project'] }}">
                <p class="help-block">Только для Yandex AI Studio. Для OpenAI оставьте пустым.</p>
            </div>
        </div>

        <div class="form-group">
            <label class="col-sm-3 control-label">Прокси</label>
            <div class="col-sm-6">
                <input type="text" name="proxy" id="ma-proxy" class="form-control"
                       value="{{ $values['proxy'] ?? '' }}" placeholder="http://egress-paris:8080">
                <p class="help-block">
                    Для OpenAI — <code>http://egress-paris:8080</code>: запросы к модели пойдут через
                    ваш сервер в Париже, OpenAI не обслуживает Россию. Для YandexGPT оставьте пустым.
                    Прокси касается только запросов помощника, почта и остальная система его не используют.
                </p>
            </div>
        </div>

        <div class="form-group">
            <label class="col-sm-3 control-label">Профиль компании</label>
            <div class="col-sm-6">
                <textarea name="company_profile" class="form-control" rows="4" maxlength="2000"
                          placeholder="Что продаёте, какие услуги оказываете, в каких городах работаете">{{ $values['company_profile'] }}</textarea>
                <p class="help-block">
                    Модель получает это как контекст, чтобы понимать, какие письма важны именно вам.
                </p>
            </div>
        </div>

        <div class="form-group">
            <label class="col-sm-3 control-label">Технические параметры</label>
            <div class="col-sm-6">
                <div class="row">
                    <div class="col-xs-4">
                        <label class="small">Схема авторизации</label>
                        <input type="text" name="auth_scheme" id="ma-auth_scheme" class="form-control" value="{{ $values['auth_scheme'] }}">
                    </div>
                    <div class="col-xs-5">
                        <label class="small">Параметр лимита токенов</label>
                        <input type="text" name="max_tokens_param" id="ma-max_tokens_param" class="form-control" value="{{ $values['max_tokens_param'] }}">
                    </div>
                    <div class="col-xs-3">
                        <label class="small">Таймаут, с</label>
                        <input type="number" name="timeout" class="form-control" min="5" max="300" value="{{ $values['timeout'] ?: 60 }}">
                    </div>
                </div>
                <div class="checkbox">
                    <label>
                        <input type="checkbox" name="strict_schema" id="ma-strict_schema" value="1" @if ($values['strict_schema'] === '1') checked @endif>
                        Строгая JSON-схема (strict) — её понимает OpenAI
                    </label>
                </div>
            </div>
        </div>

        <div class="form-group">
            <div class="col-sm-6 col-sm-offset-3">
                <button type="submit" class="btn btn-primary">Сохранить</button>
            </div>
        </div>
    </form>

    <form method="POST" action="{{ route('mailassistant.settings.test') }}" class="form-horizontal">
        {{ csrf_field() }}
        <div class="form-group">
            <div class="col-sm-6 col-sm-offset-3">
                <button type="submit" class="btn btn-default">Проверить связь с моделью</button>
                <p class="help-block">Проверяются уже сохранённые настройки: сначала «Сохранить», потом проверка.</p>
            </div>
        </div>
    </form>

    <h4 class="margin-top">Расход за 30 дней</h4>
    @if (count($stats))
        <table class="table table-striped">
            <thead>
                <tr>
                    <th>Модель</th>
                    <th>Запросов</th>
                    <th>Токенов на входе</th>
                    <th>Токенов на выходе</th>
                    <th>Ошибок</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($stats as $s)
                    <tr>
                        <td>{{ $s->model ?: '—' }}</td>
                        <td>{{ (int) $s->calls }}</td>
                        <td>{{ number_format((int) $s->prompt_tokens, 0, ',', ' ') }}</td>
                        <td>{{ number_format((int) $s->completion_tokens, 0, ',', ' ') }}</td>
                        <td>{{ (int) $s->errors }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @else
        <p class="text-help">Обращений к модели ещё не было.</p>
    @endif
</div>
@endsection

@section('javascript')
    @parent
    var maPresets = {!! json_encode($presets, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) !!};
    $('#ma-provider').on('change', function () {
        var p = maPresets[$(this).val()];
        if (!p) {
            return;
        }
        $('#ma-base_url').val(p.base_url);
        $('#ma-model').val(p.model);
        $('#ma-auth_scheme').val(p.auth_scheme);
        $('#ma-max_tokens_param').val(p.max_tokens_param);
        $('#ma-strict_schema').prop('checked', p.strict_schema === '1');
        if ($(this).val() !== 'yandex') {
            $('#ma-project').val('');
        }
    });
@endsection

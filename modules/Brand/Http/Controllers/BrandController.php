<?php

namespace Modules\Brand\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Controller;
use Modules\Brand\Services\Branding;

/**
 * Сохранение фирменного вида: название, цвета, логотипы и значок вкладки.
 *
 * Форма живёт во вкладке «Управление → Настройки → Оформление», а сохраняется сюда:
 * ядро не умеет принимать файлы в своих настройках.
 */
class BrandController extends Controller
{
    /** Картинки принимаем только растровые. SVG — это документ со скриптами, в логотипе он опасен. */
    const ALLOWED = ['png', 'jpg', 'jpeg', 'webp', 'gif', 'ico'];

    const MAX_BYTES = 1048576; // 1 МБ: логотип крупнее не нужен, а страница от него тяжелеет

    public function save(Request $request)
    {
        $this->guard();

        $errors = [];

        $company = trim((string) $request->input('company', ''));
        Branding::set('company', mb_substr($company, 0, 100));

        $footer = trim((string) $request->input('footer_text', ''));
        Branding::set('footer_text', mb_substr($footer, 0, 200));

        foreach (Branding::COLOR_FIELDS as $field) {
            $value = trim((string) $request->input($field, ''));
            if ($value === '') {
                continue;
            }
            if (!Branding::isColor($value)) {
                $errors[] = 'Цвет нужно указывать как #rrggbb — поле не сохранено.';
                continue;
            }
            Branding::set($field, strtolower($value));
        }

        foreach (Branding::IMAGE_FIELDS as $field) {
            if ($request->filled('drop_'.$field)) {
                $this->removeFile(Branding::get($field));
                Branding::set($field, '');
                Branding::bumpVersion();
                continue;
            }
            $file = $request->file($field);
            if (!$file) {
                continue;
            }
            $saved = $this->store($file, $field, $errors);
            if ($saved !== null) {
                $this->removeFile(Branding::get($field));
                Branding::set($field, $saved);
                Branding::bumpVersion();
            }
        }

        // Сброс кэшей: собранный файл стилей и закэшированные настройки иначе
        // отдавались бы ещё несколько минут.
        \Helper::clearCache();

        if ($errors) {
            \Session::flash('flash_error_floating', implode(' ', array_unique($errors)));
        } else {
            \Session::flash('flash_success_floating', 'Оформление сохранено.');
        }

        return redirect()->route('settings', ['section' => 'brand']);
    }

    /** Возврат к виду по умолчанию: удобно, когда перекрасили и хочется начать заново. */
    public function reset()
    {
        $this->guard();

        foreach (Branding::IMAGE_FIELDS as $field) {
            $this->removeFile(Branding::get($field));
        }
        foreach (Branding::fields() as $field) {
            Branding::set($field, '');
        }
        Branding::bumpVersion();
        \Helper::clearCache();
        \Session::flash('flash_success_floating', 'Вернули вид по умолчанию.');

        return redirect()->route('settings', ['section' => 'brand']);
    }

    /**
     * Сохранение картинки. Имя файла придумываем сами: так загруженный файл не может
     * перезаписать чужой и не утащит за собой расширение вроде .php.
     */
    private function store(UploadedFile $file, string $field, array &$errors): ?string
    {
        if (!$file->isValid()) {
            $errors[] = 'Файл «'.$file->getClientOriginalName().'» не загрузился.';

            return null;
        }
        $ext = strtolower((string) $file->getClientOriginalExtension());
        if (!in_array($ext, self::ALLOWED, true)) {
            $errors[] = 'Картинка должна быть '.implode(', ', self::ALLOWED).'.';

            return null;
        }
        if ($file->getSize() > self::MAX_BYTES) {
            $errors[] = 'Картинка больше 1 МБ — уменьшите файл.';

            return null;
        }
        // Проверяем содержимое, а не только расширение: переименованный документ не пройдёт.
        if ($ext !== 'ico' && @getimagesize($file->getRealPath()) === false) {
            $errors[] = 'Это не картинка.';

            return null;
        }

        $dir = Branding::modulePath('Public/'.Branding::UPLOAD_DIR);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true)) {
            $errors[] = 'Папка для картинок недоступна для записи.';

            return null;
        }

        $name = $field.'-'.bin2hex(random_bytes(4)).'.'.$ext;
        try {
            $file->move($dir, $name);
        } catch (\Throwable $e) {
            \Log::error('[brand] загрузка картинки: '.$e->getMessage());
            $errors[] = 'Не удалось сохранить файл на диск.';

            return null;
        }

        return $name;
    }

    private function removeFile(string $file): void
    {
        if ($file === '' || !Branding::uploadExists($file)) {
            return;
        }
        @unlink(Branding::modulePath('Public/'.Branding::UPLOAD_DIR.'/'.$file));
    }

    private function guard(): void
    {
        if (!auth()->user() || !auth()->user()->isAdmin()) {
            abort(403);
        }
    }
}

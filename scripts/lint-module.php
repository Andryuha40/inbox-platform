<?php
// Проверка модуля до включения: php -l каждого файла, компиляция каждого Blade-шаблона, валидность JSON.
// Запуск: php lint-module.php /tmp/tb-stage/TaskBoard
require '/www/html/vendor/autoload.php';
$app = require '/www/html/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$dir = $argv[1];
$fail = 0;
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    $p = $f->getPathname();
    $out = [];
    $code = 0;
    if (substr($p, -10) === '.blade.php') {
        $tmp = tempnam('/tmp', 'blade');
        file_put_contents($tmp, app('blade.compiler')->compileString(file_get_contents($p)));
        exec('php -l '.escapeshellarg($tmp).' 2>&1', $out, $code);
        unlink($tmp);
    } elseif (substr($p, -4) === '.php') {
        exec('php -l '.escapeshellarg($p).' 2>&1', $out, $code);
    } elseif (substr($p, -5) === '.json') {
        json_decode(file_get_contents($p));
        $code = json_last_error() ? 1 : 0;
        $out = [json_last_error_msg()];
    } else {
        continue;
    }
    echo ($code ? 'СБОЙ ' : 'ok   ').substr($p, strlen($dir) + 1)."\n";
    if ($code) {
        $fail++;
        echo '     '.implode("\n     ", $out)."\n";
    }
}
echo $fail ? "Итог: сбоев $fail\n" : "Итог: всё чисто\n";
exit($fail ? 1 : 0);

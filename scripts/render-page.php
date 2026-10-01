<?php
// Отрисовка страницы от имени сотрудника без браузера. Каждую страницу — отдельным процессом.
// Запуск: php render-page.php <uri> <user_id> <фрагмент разметки> [<фрагмент> ...]
// Код выхода 0 — страница отдала 200 и все фрагменты на месте.
ob_start();
require '/www/html/vendor/autoload.php';
$app = require '/www/html/bootstrap/app.php';

$uri = $argv[1];
$userId = (int) $argv[2];
$markers = array_slice($argv, 3);

// Запрос строим на адресе приложения: он https, и при http-запросе FreeScout
// отвечает перенаправлением, а не страницей.
$base = rtrim((string) (require '/www/html/config/app.php')['url'], '/');
$request = Illuminate\Http\Request::create($base.$uri, 'GET');
$app->instance('request', $request);
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$kernel->bootstrap();
auth()->setUser(App\User::find($userId));

$response = $kernel->handle($request);
$html = (string) $response->getContent();
$noise = ob_get_clean();

$ok = $response->getStatusCode() === 200;
echo $uri.' — код '.$response->getStatusCode()."\n";
if ($response->isRedirection()) {
    echo '  перенаправление на: '.$response->headers->get('Location')."\n";
}
if (!empty($response->exception)) {
    $e = $response->exception;
    echo '  исключение: '.get_class($e).': '.$e->getMessage().' в '.$e->getFile().':'.$e->getLine()."\n";
    // Ошибка в шаблоне: показать строку скомпилированного Blade, где она случилась.
    $origin = $e->getPrevious() ?: $e;
    foreach (array_merge([['file' => $origin->getFile(), 'line' => $origin->getLine()]], $origin->getTrace()) as $frame) {
        if (!empty($frame['file']) && strpos($frame['file'], '/storage/framework/views/') !== false) {
            $lines = file($frame['file']);
            echo '  шаблон, строка '.$frame['line'].': '.trim(mb_substr($lines[$frame['line'] - 1] ?? '', 0, 400))."\n";
            break;
        }
    }
}
if (trim($noise) !== '') {
    echo '  посторонний вывод: '.mb_substr(trim($noise), 0, 300)."\n";
}
foreach ($markers as $m) {
    $found = strpos($html, $m) !== false;
    $ok = $ok && $found;
    echo '  '.($found ? 'есть ' : 'НЕТ  ').$m."\n";
}
exit($ok ? 0 : 1);

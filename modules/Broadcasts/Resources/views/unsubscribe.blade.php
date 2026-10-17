<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Отписка от рассылки</title>
    <style>
        body { margin: 0; background: #f4f6f8; font-family: -apple-system, "Segoe UI", Roboto, Arial, sans-serif; color: #2a3b47; }
        .box { max-width: 440px; margin: 12vh auto 0; background: #fff; border-radius: 10px; padding: 28px 26px; box-shadow: 0 2px 12px rgba(0,0,0,.06); text-align: center; }
        h1 { font-size: 20px; margin: 0 0 12px; }
        p { color: #4d5d6a; line-height: 1.5; }
        button { background: #3f6ea8; color: #fff; border: 0; border-radius: 6px; padding: 10px 22px; font-size: 15px; cursor: pointer; }
        button:hover { background: #2f5586; }
        @media (max-width: 480px) { .box { margin: 6vh 16px 0; } }
    </style>
</head>
<body>
<div class="box">
    @if (!$contact)
        <h1>Ссылка устарела</h1>
        <p>Такого получателя уже нет в списках — писем по этой рассылке больше не будет.</p>
    @elseif ($done)
        <h1>Вы отписаны</h1>
        <p>Письма рассылки на {{ $contact->email }} больше не придут.</p>
    @else
        <h1>Отписаться от рассылки?</h1>
        <p>Письма на {{ $contact->email }} больше не будут приходить.</p>
        <form method="POST">
            <button type="submit">Отписаться</button>
        </form>
    @endif
</div>
</body>
</html>

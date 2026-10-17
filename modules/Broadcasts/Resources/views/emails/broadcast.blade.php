<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
</head>
<body style="margin:0;padding:0;background:#f4f6f8;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f6f8;">
    <tr>
        <td align="center" style="padding:24px 12px;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;background:#ffffff;border-radius:8px;">
                <tr>
                    <td style="padding:28px 28px 14px;font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.55;color:#2a3b47;">
                        {!! $body !!}
                    </td>
                </tr>
            </table>
            @if ($unsubscribe)
                <p style="max-width:600px;margin:14px auto 0;font-family:Arial,Helvetica,sans-serif;font-size:12px;line-height:1.5;color:#8a96a0;">
                    Вы получили это письмо от «{{ $sender }}».
                    <a href="{{ $unsubscribe }}" style="color:#8a96a0;">Отписаться от рассылки</a>
                </p>
            @endif
        </td>
    </tr>
</table>
</body>
</html>

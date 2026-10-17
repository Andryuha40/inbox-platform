<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <style>
        /* Картинки из редактора не должны вылезать за ширину письма на телефоне. */
        img { max-width: 100%; height: auto; }
        table.bc-table td, table.bc-table th { border: 1px solid #dfe5ea; padding: 6px 8px; }
        h1 { font-size: 24px; margin: 0 0 14px; }
        h2 { font-size: 20px; margin: 0 0 12px; }
        h3 { font-size: 17px; margin: 0 0 10px; }
        p { margin: 0 0 14px; }
        blockquote { margin: 0 0 14px; padding: 4px 14px; border-left: 3px solid #dfe5ea; color: #5b6b78; }
        a { color: #2f5d8c; }
    </style>
</head>
<body style="margin:0;padding:0;background:#f4f6f8;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f6f8;">
    <tr>
        <td align="center" style="padding:24px 12px;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;background:#ffffff;border-radius:8px;">
                <tr>
                    <td style="padding:28px 28px 14px;font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.55;color:#2a3b47;text-align:left;">
                        {!! $body !!}
                    </td>
                </tr>
            </table>
            {!! $footer !!}
        </td>
    </tr>
</table>
</body>
</html>

@use('App\Support\Preheader')
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="x-apple-disable-message-reformatting">
    <meta name="color-scheme" content="light">
    <meta name="supported-color-schemes" content="light">
@isset($subject)
    <title>{{ $subject }}</title>
@endisset
    <style>
        :root { color-scheme: light; supported-color-schemes: light; }
        body { margin: 0; padding: 0; background-color: #ffffff; }
        img { max-width: 100%; height: auto; }
    </style>
    <!--[if mso]><style>body, table, td { font-family: Arial, Helvetica, sans-serif; }</style><![endif]-->
</head>
<body style="margin:0;padding:0;background-color:#ffffff;">
{!! Preheader::html($previewText ?? null) !!}
<!--[if mso]><table role="presentation" width="640" align="center" cellpadding="0" cellspacing="0" border="0"><tr><td><![endif]-->
<div style="max-width:640px;margin:0 auto;padding:16px 20px;box-sizing:border-box;font-family:Arial, Helvetica, sans-serif;font-size:16px;line-height:1.5;color:#1f2937;">
{!! $htmlContent !!}
</div>
<!--[if mso]></td></tr></table><![endif]-->
</body>
</html>

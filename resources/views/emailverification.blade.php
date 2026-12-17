<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Verify your email</title>
</head>
<body style="font-family: Arial, sans-serif; background:#f4f4f4; padding:24px; color:#1b1b18;">
    <div style="max-width:480px;margin:0 auto;background:#fff;border-radius:8px;padding:24px;">
        <h2 style="margin-top:0;">Verify your email</h2>
        <p>Hi {{ $userName }},</p>
        <p>Use this code to finish creating your DimbaCast account:</p>
        <p style="text-align:center;margin:24px 0;">
            <span style="display:inline-block;font-size:32px;letter-spacing:10px;font-weight:bold;padding:12px 20px;background:#f4f4f4;border-radius:8px;">{{ $code }}</span>
        </p>
        <p style="color:#706f6c;font-size:13px;">
            The code expires in {{ $ttlMinutes }} minutes. You can enter it on the
            <a href="{{ $pageUrl }}">verification page</a>.
        </p>
        <p style="color:#706f6c;font-size:13px;">If you didn't create an account, you can ignore this email.</p>
    </div>
</body>
</html>

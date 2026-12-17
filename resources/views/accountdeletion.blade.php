<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Confirm account deletion</title>
</head>
<body style="font-family: Arial, sans-serif; background:#f4f4f4; padding:24px; color:#1b1b18;">
    <div style="max-width:480px;margin:0 auto;background:#fff;border-radius:8px;padding:24px;">
        <h2 style="margin-top:0;">Confirm account deletion</h2>
        <p>Hi {{ $userName }},</p>
        <p>Someone asked to permanently delete your DimbaCast account. To confirm it was you, enter this code in the app:</p>
        <p style="text-align:center;margin:24px 0;">
            <span style="display:inline-block;font-size:32px;letter-spacing:10px;font-weight:bold;padding:12px 20px;background:#f4f4f4;border-radius:8px;">{{ $code }}</span>
        </p>
        <p style="color:#706f6c;font-size:13px;">
            The code expires in {{ $ttlMinutes }} minutes. Once you confirm, your account is deleted and this cannot be undone.
        </p>
        <p style="color:#b42318;font-size:13px;">
            If this wasn't you, do not share the code. Someone may know your password, so change it now.
        </p>
    </div>
</body>
</html>

<!DOCTYPE html>
<html lang="en">
<body style="margin:0;background:#f3f6f5;font-family:Inter,Segoe UI,Arial,sans-serif;color:#0f1f1a">
  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="padding:32px 12px">
    <tr><td align="center">
      <table role="presentation" width="520" cellpadding="0" cellspacing="0" style="background:#fff;border-radius:16px;overflow:hidden;box-shadow:0 8px 30px rgba(6,78,59,.08)">
        <tr><td style="background:linear-gradient(135deg,#064e3b,#0d9488);padding:24px 32px;color:#fff;font-size:20px;font-weight:700">{{ config('app.name') }}</td></tr>
        <tr><td style="padding:32px">
          <p style="margin:0 0 16px;font-size:15px">Use this code to continue:</p>
          <p style="margin:0 0 24px;font-size:34px;letter-spacing:10px;font-weight:700;color:#065f46">{{ $code }}</p>
          <p style="margin:0;font-size:13px;color:#5b6b66">It expires in {{ $minutes }} minutes. If you didn't request it, you can ignore this email.</p>
        </td></tr>
      </table>
    </td></tr>
  </table>
</body>
</html>

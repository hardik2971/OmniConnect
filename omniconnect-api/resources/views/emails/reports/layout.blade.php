{{-- Shared shell for analytics/backup mails (port of src/contents/*-mail.html header + footer). --}}
@php
    $appName = config('app.name');
    $appUrl = rtrim((string) config('services.frontend_url'), '/');
    $websiteUrl = (string) config('services.website_url');
    $supportEmail = config('services.support.email') ?: config('mail.from.address');
    $supportUrl = config('services.support.url');
    $supportWhatsapp = preg_replace('/\D/', '', (string) config('services.support.whatsapp'));
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>@yield('title')</title>
</head>
<body style="margin:0;padding:0;background:#ffffff;font-family:Arial,Helvetica,sans-serif;-webkit-font-smoothing:antialiased;">
  <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="background:#ffffff;">
    <tr>
      <td align="center" style="padding:32px 16px;">
        <table role="presentation" width="600" cellspacing="0" cellpadding="0" border="0"
               style="width:100%;max-width:600px;background:#ffffff;border:1px solid #d7e1dc;border-radius:12px;overflow:hidden;">
          <tr>
            <td style="padding:24px 32px;background-color:#00a46c;background-image:linear-gradient(135deg,#00a46c 0%,#007950 100%);">
              <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0">
                <tr>
                  <td valign="middle">
                    <a href="{{ $appUrl }}" style="color:#ffffff;font-size:24px;font-weight:700;line-height:1.2;text-decoration:none;">{{ $appName }}</a>
                    <p style="margin:4px 0 0;color:#d6f5e6;font-size:13px;line-height:1.4;">AI Powered business growth</p>
                  </td>
                  @if (! empty($businessCode))
                  <td valign="middle" align="right" style="padding-left:16px;white-space:nowrap;">
                    <p style="margin:0;color:#d6f5e6;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:0.6px;">Business ID</p>
                    <p style="margin:4px 0 0;color:#ffffff;font-size:16px;font-weight:700;letter-spacing:0.4px;">{{ $businessCode }}</p>
                  </td>
                  @endif
                </tr>
              </table>
            </td>
          </tr>
          <tr>
            <td style="padding:32px;">
              @yield('body')
            </td>
          </tr>
          <tr>
            <td style="padding:24px 32px;background:#f2f9f5;border-top:1px solid #d7e1dc;">
              <p style="margin:0 0 6px;color:#0c1f17;font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:0.6px;">Need help?</p>
              <p style="margin:0 0 16px;font-size:13px;line-height:1.8;">
                @if ($supportEmail)<a href="mailto:{{ $supportEmail }}" style="color:#007950;font-weight:600;text-decoration:none;">{{ $supportEmail }}</a>@endif
                @if ($supportWhatsapp)<span style="color:#afbbb5;">&nbsp;&bull;&nbsp;</span><a href="https://wa.me/{{ $supportWhatsapp }}" style="color:#007950;font-weight:600;text-decoration:none;">WhatsApp support</a>@endif
                @if ($supportUrl)<span style="color:#afbbb5;">&nbsp;&bull;&nbsp;</span><a href="{{ $supportUrl }}" style="color:#007950;font-weight:600;text-decoration:none;">Help center</a>@endif
                <span style="color:#afbbb5;">&nbsp;&bull;&nbsp;</span><a href="{{ $websiteUrl }}" style="color:#007950;font-weight:600;text-decoration:none;">Visit {{ $appName }}</a>
              </p>
              @hasSection('footer_note')
              <p style="margin:0 0 6px;color:#67756f;font-size:12px;line-height:1.6;">@yield('footer_note')</p>
              @endif
              <p style="margin:0;color:#67756f;font-size:12px;line-height:1.6;">&copy; {{ date('Y') }} {{ $appName }}. All rights reserved.</p>
            </td>
          </tr>
        </table>
      </td>
    </tr>
  </table>
</body>
</html>

<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Customer data request for {{ $shopDomain }} – {{ $appName }}</title>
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
                  @if ($businessCode)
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
              <h1 style="margin:0 0 16px;color:#0c1f17;font-size:22px;font-weight:700;line-height:1.3;">Your customer data request</h1>
              <p style="margin:0 0 24px;color:#67756f;font-size:14px;line-height:1.6;">Your store asked Shopify for the data {{ $appName }} holds about one of your customers. The JSON file attached to this email contains everything we store about them: Shopify orders, abandoned checkouts and the WhatsApp contact created from them. An empty file means we hold no data about this customer.</p>
              <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0"
                     style="border-collapse:separate;border-spacing:0;background:#f2f9f5;border:1px solid #d7e1dc;border-radius:8px;">
                <tr>
                  <td style="padding:10px 16px;color:#67756f;font-size:13px;border-bottom:1px solid #eaf0ed;">Store</td>
                  <td style="padding:10px 16px;color:#0c1f17;font-size:13px;font-weight:600;text-align:right;border-bottom:1px solid #eaf0ed;">{{ $shopDomain }}</td>
                </tr>
                <tr>
                  <td style="padding:10px 16px;color:#67756f;font-size:13px;border-bottom:1px solid #eaf0ed;">Shopify request ID</td>
                  <td style="padding:10px 16px;color:#0c1f17;font-size:13px;font-weight:600;text-align:right;border-bottom:1px solid #eaf0ed;">{{ $dataRequestId }}</td>
                </tr>
                <tr>
                  <td style="padding:10px 16px;color:#67756f;font-size:13px;border-bottom:1px solid #eaf0ed;">Records included</td>
                  <td style="padding:10px 16px;color:#0c1f17;font-size:13px;font-weight:600;text-align:right;border-bottom:1px solid #eaf0ed;">{{ $recordCount }}</td>
                </tr>
                <tr>
                  <td style="padding:10px 16px;color:#67756f;font-size:13px;">File</td>
                  <td style="padding:10px 16px;color:#0c1f17;font-size:13px;font-weight:600;text-align:right;">{{ $fileName }}</td>
                </tr>
              </table>
              <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="margin:24px 0 0;">
                <tr>
                  <td style="padding:14px 16px;background:#fff8eb;border-left:4px solid #f59e0b;color:#8a5300;border-radius:0 8px 8px 0;font-size:13px;line-height:1.6;">
                    <strong>Personal data:</strong> this file contains your customer's personal information. Pass it to the customer as your privacy obligations require, and don't forward it anywhere else.
                  </td>
                </tr>
              </table>
            </td>
          </tr>
          <tr>
            <td style="padding:24px 32px;background:#f2f9f5;border-top:1px solid #d7e1dc;">
              <p style="margin:0 0 6px;color:#0c1f17;font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:0.6px;">Need help?</p>
              <p style="margin:0 0 16px;font-size:13px;line-height:1.8;">
                @if ($supportEmail)
                <a href="mailto:{{ $supportEmail }}" style="color:#007950;font-weight:600;text-decoration:none;">{{ $supportEmail }}</a>
                <span style="color:#afbbb5;">&nbsp;&bull;&nbsp;</span>
                @endif
                <a href="{{ $websiteUrl }}" style="color:#007950;font-weight:600;text-decoration:none;">Visit {{ $appName }}</a>
              </p>
              <p style="margin:0 0 6px;color:#67756f;font-size:12px;line-height:1.6;">You received this email because your Shopify store requested customer data held by {{ $appName }}.</p>
              <p style="margin:0;color:#67756f;font-size:12px;line-height:1.6;">&copy; {{ date('Y') }} {{ $appName }}. All rights reserved.</p>
            </td>
          </tr>
        </table>
      </td>
    </tr>
  </table>
</body>
</html>

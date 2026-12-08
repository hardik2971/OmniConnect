@extends('emails.reports.layout')
@section('title', 'Your WhatsApp Chat Backup is Ready – '.$fileName)
@section('body')
  <h1 style="margin:0 0 16px;color:#0c1f17;font-size:22px;font-weight:700;line-height:1.3;">Your chat backup is ready</h1>
  <p style="margin:0 0 24px;color:#67756f;font-size:14px;line-height:1.6;">Your WhatsApp conversations have been exported and archived. The encrypted ZIP file attached to this email can be restored from Settings → Backups.</p>
  @include('emails.reports._rows', ['rows' => ['File' => $fileName, 'Exported on' => $exportedAt]])
  <p style="margin:24px 0 8px;color:#0c1f17;font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:0.6px;">What's included</p>
  <ul style="margin:0 0 24px;padding-left:20px;color:#67756f;font-size:13px;line-height:1.6;">
    <li style="margin:4px 0;">Every conversation, encrypted as a separate file</li>
    <li style="margin:4px 0;">Full message history with timestamps</li>
    <li style="margin:4px 0;">Contact names and phone numbers, tags and notes</li>
  </ul>
  <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0">
    <tr>
      <td style="padding:14px 16px;background:#fff8eb;border-left:4px solid #f59e0b;color:#8a5300;border-radius:0 8px 8px 0;font-size:13px;line-height:1.6;">
        <strong>Security:</strong> Keep this backup file safe as it contains your conversation history. Store it in a secure location.
      </td>
    </tr>
  </table>
@endsection

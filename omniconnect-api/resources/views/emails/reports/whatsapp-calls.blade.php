@extends('emails.reports.layout')
@section('title', 'Weekly WhatsApp Calls Analytics Report – Business ID '.$businessCode)
@section('body')
  <h1 style="margin:0 0 16px;color:#0c1f17;font-size:22px;font-weight:700;line-height:1.3;">Weekly WhatsApp Calls Analytics Report</h1>
  <p style="margin:0 0 24px;color:#67756f;font-size:13px;line-height:1.6;">Report period: <strong style="color:#0c1f17;">{{ $dateRange }}</strong></p>
  @include('emails.reports._rows', ['rows' => [
      'Total Call Volume' => $totalCallVolume,
      'Outbound Attempted Calls' => $outboundAttempted,
      'Outbound Connected Calls' => $outboundConnected,
      'Inbound Answered Calls' => $inboundAnswered,
      'Missed Calls' => $missedCalls,
      'Avg Call Duration' => $avgCallDuration,
      'Total Call Duration' => $totalCallDuration,
      'Outbound Connection Rate' => $outboundConnectionRate,
      'Inbound Missed Rate' => $inboundMissedRate,
  ]])
  <p style="margin:24px 0 0;color:#67756f;font-size:13px;line-height:1.6;">A CSV file with call-level details for this period is attached to this email.</p>
@endsection
@section('footer_note', 'This is an automated report from '.config('app.name').'. To change or stop these reports, update the schedule in WhatsApp Calls Analytics.')

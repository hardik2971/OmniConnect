@extends('emails.reports.layout')
@section('title', 'Weekly Team Inbox Analytics Report – Business ID '.$businessCode)
@section('body')
  <h1 style="margin:0 0 16px;color:#0c1f17;font-size:22px;font-weight:700;line-height:1.3;">Weekly Team Inbox Analytics Report</h1>
  <p style="margin:0 0 24px;color:#67756f;font-size:13px;line-height:1.6;">Report period: <strong style="color:#0c1f17;">{{ $dateRange }}</strong></p>
  @include('emails.reports._rows', ['rows' => [
      'Open Tickets' => $openTickets,
      'Pending Tickets' => $pendingTickets,
      'Solved Tickets' => $solvedTickets,
      'Expired Tickets' => $expiredTickets,
      'Missed Chats' => $missedChats,
      'Avg First Response Time' => $avgFirstResponseTime,
      'Avg Resolution Time' => $avgResolutionTime,
  ]])
  <p style="margin:24px 0 0;color:#67756f;font-size:13px;line-height:1.6;">A CSV file with ticket-level details for this period is attached to this email.</p>
@endsection
@section('footer_note', 'This is an automated report from '.config('app.name').'. To change or stop these reports, update the schedule in Inbox Analytics.')

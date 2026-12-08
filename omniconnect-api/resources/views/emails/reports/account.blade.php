@extends('emails.reports.layout')
@section('title', $cadence.' account report – Business ID '.$businessCode)
@section('body')
  <h1 style="margin:0 0 16px;color:#0c1f17;font-size:22px;font-weight:700;line-height:1.3;">{{ $cadence }} Account Report</h1>
  <p style="margin:0 0 8px;color:#67756f;font-size:13px;line-height:1.6;">Report period: <strong style="color:#0c1f17;">{{ $dateRange }}</strong></p>
  @include('emails.reports._rows', ['heading' => 'Conversations', 'rows' => [
      'New conversations' => $openedTickets,
      'Solved <span style="color:#8a9690;">(bot '.e($solvedByBot).' / agent '.e($solvedByOperator).')</span>' => $solvedTickets,
      'Currently open' => $openTickets,
      'Currently pending' => $pendingTickets,
      'Expired' => $expiredTickets,
      'Missed chats' => $missedChats,
  ]])
  @include('emails.reports._rows', ['heading' => 'Response times', 'rows' => [
      'Avg first response' => $avgFirstResponseTime,
      'Avg resolution' => $avgResolutionTime,
  ]])
  @include('emails.reports._rows', ['heading' => 'Messages', 'rows' => [
      'Sent' => $messagesSent,
      'Received' => $messagesReceived,
      'Delivered' => $messagesDelivered,
      'Read' => $messagesRead,
      'Failed' => $messagesFailed,
  ]])
  @include('emails.reports._rows', ['heading' => 'Contacts', 'rows' => ['New contacts added' => $newContacts]])
@endsection
@section('footer_note', 'This is an automated report from '.config('app.name').'. To change or stop these reports, update the schedule in Account Settings → Send report schedule.')

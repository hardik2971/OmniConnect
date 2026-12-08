{{-- Metric table: $rows = [label => value, …]; optional $heading. --}}
@if (! empty($heading))
<p style="margin:24px 0 8px;color:#0c1f17;font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:0.6px;">{{ $heading }}</p>
@endif
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0"
       style="border-collapse:separate;border-spacing:0;background:#f2f9f5;border:1px solid #d7e1dc;border-radius:8px;">
  @foreach ($rows as $label => $value)
  <tr>
    <td style="padding:10px 16px;color:#67756f;font-size:13px;{{ $loop->last ? '' : 'border-bottom:1px solid #eaf0ed;' }}">{!! $label !!}</td>
    <td style="padding:10px 16px;color:#0c1f17;font-size:13px;font-weight:600;text-align:right;{{ $loop->last ? '' : 'border-bottom:1px solid #eaf0ed;' }}">{{ $value }}</td>
  </tr>
  @endforeach
</table>

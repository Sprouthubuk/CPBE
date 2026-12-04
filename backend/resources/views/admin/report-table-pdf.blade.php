{{-- SOW 2.14: a report exported as PDF (the same rows as the Excel / CSV export). --}}
<!DOCTYPE html>
<html lang="en-GB"><head><meta charset="utf-8"><title>{{ $title }}</title>
<style>
  body{font-family:DejaVu Sans,sans-serif;font-size:9px;color:#111}
  h1{font-size:15px;margin:0 0 2px}
  .meta{color:#555;margin:0 0 10px}
  table{width:100%;border-collapse:collapse}
  th{background:#eee;text-align:left;font-weight:bold}
  th,td{padding:3px 4px;border-bottom:1px solid #ddd;vertical-align:top}
</style></head>
<body>
  <h1>{{ $title }}</h1>
  <p class="meta">{{ $period }} · made {{ now('Europe/London')->format('j M Y, H:i') }} UK time · {{ config('app.name') }}</p>
  <table>
    @foreach ($rows as $i => $row)
      <tr>@foreach ($row as $cell)@if ($i === 0)<th>{{ $cell }}</th>@else<td>{{ is_float($cell) ? number_format($cell, 2) : $cell }}</td>@endif @endforeach</tr>
    @endforeach
  </table>
</body></html>

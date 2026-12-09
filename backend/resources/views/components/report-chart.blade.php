{{--
    A graph for the admin reports (SOW 2.14: "graphs as well as figures"). Drawn on the server as plain SVG, so it needs no
    script, shows in the PDF exports and reads the same in light and dark mode. The figures it draws are always in a table
    beside it as well.

    type:   'bar' (grouped bars, one group per label), 'line' (one line per series) or 'hbar' (one series, a row per label:
            for long labels such as cost types)
    labels: the x-axis labels, in order
    series: [['name' => 'Revenue', 'values' => [..]], ...]; values are pence when money is true
    money:  format values as pounds (pence in); otherwise numbers with an optional suffix ('%')
    image:  for the PDF (dompdf draws SVG only as an image): fixed colours, sent as an <img>
--}}
@props(['type' => 'bar', 'labels' => [], 'series' => [], 'money' => true, 'suffix' => '', 'label' => 'Chart', 'height' => 220, 'width' => 720, 'image' => false])
@php
    $labels = array_values(array_map('strval', $labels));
    $series = array_values(array_filter($series, fn ($s) => ! empty($s['values'])));
    $ink = $image ? '#334155' : 'currentColor';
    $palette = [$image ? '#16a34a' : 'var(--primary-500)', '#94a3b8', '#f59e0b', '#3b82f6', '#a855f7', '#14b8a6'];
    $W = (int) $width; $H = (int) $height; $L = 64; $R = 12; $T = 10; $B = 30;
    $values = collect($series)->flatMap(fn ($s) => array_values($s['values']))->filter(fn ($v) => $v !== null)->map(fn ($v) => (float) $v);
    $hi = max(0.0, (float) ($values->max() ?? 0)); $lo = min(0.0, (float) ($values->min() ?? 0));
    if ($hi == $lo) { $hi = $lo + ($money ? 10000 : 10); }
    $raw = ($hi - $lo) / 4;
    $mag = 10 ** floor(log10($raw));
    $step = collect([1, 2, 2.5, 5, 10])->map(fn ($f) => $f * $mag)->first(fn ($s) => $s >= $raw) ?? 10 * $mag;
    $top = ceil($hi / $step) * $step; $bottom = floor($lo / $step) * $step;
    $plotH = $H - $T - $B; $plotW = $W - $L - $R;
    $y = fn ($v) => round($T + ($top - $v) / ($top - $bottom) * $plotH, 1);
    $n = max(1, count($labels)); $slot = $plotW / $n;
    $full = fn ($v) => $money ? (($v < 0 ? '−' : '').'£'.number_format(abs($v) / 100, fmod(abs($v), 100) == 0 ? 0 : 2)) : number_format($v, fmod($v, 1) == 0 ? 0 : 1).$suffix;
    $axis = function ($v) use ($money, $suffix) {
        $sign = $v < 0 ? '−' : ''; $a = abs($v) / ($money ? 100 : 1); $p = $money ? '£' : '';
        $txt = $a >= 1000000 ? round($a / 1000000, 1).'m' : ($a >= 10000 ? round($a / 1000).'k' : ($a >= 1000 ? round($a / 1000, 1).'k' : (string) round($a, $a < 10 ? 2 : 0)));

        return $sign.$p.$txt.($money ? '' : $suffix);
    };
    $every = max(1, (int) ceil($n / 10));
    $chars = max(4, min(16, (int) floor($slot * $every / 6.5)));
    $short = fn ($s, $max = null) => mb_strlen($s) > ($max ?? $chars) ? mb_substr($s, 0, ($max ?? $chars) - 1).'…' : $s;
    if ($type === 'hbar') {
        $H = 16 + 26 * $n; $L = (int) min(210, $W * .42); $R = 80;
        $hmax = max(1.0, $hi);
    }
    $ticks = [];
    for ($t = $bottom; $t <= $top + $step / 2; $t += $step) { $ticks[] = $t; }
    $groups = max(1, count($series)); $barW = max(1, min(40, $slot * 0.8 / $groups));
@endphp
@if ($series && $labels)
    <figure {{ $attributes->merge(['style' => 'margin:0 0 12px']) }} data-chart="{{ $type }}">
        @php(ob_start())
        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 {{ $W }} {{ $H }}" width="{{ $image ? $W : '100%' }}" {!! $image ? 'height="'.$H.'"' : '' !!} role="img" aria-label="{{ $label }}" style="display:block;max-height:{{ $H + 40 }}px;font-family:inherit" font-family="Helvetica, Arial, sans-serif">
            <title>{{ $label }}</title>
            @if ($type === 'hbar')
                @php($vals = array_values($series[0]['values']))
                @foreach ($labels as $i => $lab)
                    @php($v = max(0.0, (float) ($vals[$i] ?? 0)))
                    @php($w = round(($W - $L - $R) * $v / $hmax, 1))
                    <text x="{{ $L - 8 }}" y="{{ 8 + 26 * $i + 16 }}" text-anchor="end" font-size="12" fill="{{ $ink }}" fill-opacity=".75">{{ $short($lab, 30) }}</text>
                    <rect x="{{ $L }}" y="{{ 8 + 26 * $i + 4 }}" width="{{ max(1, $w) }}" height="16" rx="2" fill="{{ $series[0]['colour'] ?? $palette[0] }}"><title>{{ $lab }}: {{ $full($v) }}</title></rect>
                    <text x="{{ $L + max(1, $w) + 6 }}" y="{{ 8 + 26 * $i + 16 }}" font-size="12" fill="{{ $ink }}" fill-opacity=".75">{{ $full($v) }}</text>
                @endforeach
            @else
            @foreach ($ticks as $t)
                <line x1="{{ $L }}" x2="{{ $W - $R }}" y1="{{ $y($t) }}" y2="{{ $y($t) }}" stroke="{{ $ink }}" stroke-opacity="{{ $t == 0 ? '.45' : '.12' }}" />
                <text x="{{ $L - 6 }}" y="{{ $y($t) + 4 }}" text-anchor="end" font-size="11" fill="{{ $ink }}" fill-opacity=".6">{{ $axis($t) }}</text>
            @endforeach
            @foreach ($labels as $i => $lab)
                @if ($i % $every === 0)
                    <text x="{{ round($L + $slot * ($i + .5), 1) }}" y="{{ $H - 10 }}" text-anchor="middle" font-size="11" fill="{{ $ink }}" fill-opacity=".6">{{ $short($lab) }}</text>
                @endif
            @endforeach
            @foreach ($series as $si => $s)
                @php($colour = $s['colour'] ?? $palette[$si % count($palette)])
                @php($vals = array_values($s['values']))
                @if ($type === 'line')
                    @php($pts = collect($vals)->map(fn ($v, $i) => $v === null ? null : round($L + $slot * ($i + .5), 1).','.$y((float) $v))->filter()->implode(' '))
                    <polyline points="{{ $pts }}" fill="none" stroke="{{ $colour }}" stroke-width="2.5" stroke-linejoin="round" stroke-linecap="round" />
                    @foreach ($vals as $i => $v)
                        @if ($v !== null && isset($labels[$i]))
                            <circle cx="{{ round($L + $slot * ($i + .5), 1) }}" cy="{{ $y((float) $v) }}" r="{{ $n > 40 ? 2 : 3.5 }}" fill="{{ $colour }}"><title>{{ $s['name'] }} · {{ $labels[$i] }}: {{ $full((float) $v) }}</title></circle>
                        @endif
                    @endforeach
                @else
                    @foreach ($vals as $i => $v)
                        @if ($v !== null && isset($labels[$i]))
                            @php($x = round($L + $slot * $i + ($slot - $barW * $groups) / 2 + $barW * $si, 1))
                            @php([$y1, $y2] = [min($y(0), $y((float) $v)), max($y(0), $y((float) $v))])
                            <rect x="{{ $x }}" y="{{ $y1 }}" width="{{ round(max(1, $barW - ($groups > 1 ? 2 : 1)), 1) }}" height="{{ max(1, round($y2 - $y1, 1)) }}" rx="2"
                                fill="{{ $v < 0 && $groups === 1 ? '#ef4444' : $colour }}"><title>{{ $s['name'] }} · {{ $labels[$i] }}: {{ $full((float) $v) }}</title></rect>
                        @endif
                    @endforeach
                @endif
            @endforeach
            @endif
        </svg>
        @php($svg = ob_get_clean())
        @if ($image)
            <img src="data:image/svg+xml;base64,{{ base64_encode($svg) }}" alt="{{ $label }}" style="width:100%;max-width:{{ $W }}px">
        @else
            {!! $svg !!}
        @endif
        @if (count($series) > 1)
            <figcaption style="display:flex;flex-wrap:wrap;gap:14px;font-size:12px;opacity:.8;margin-top:4px">
                @foreach ($series as $si => $s)
                    <span style="display:inline-flex;align-items:center;gap:6px"><span style="width:12px;height:12px;border-radius:3px;background:{{ $s['colour'] ?? $palette[$si % count($palette)] }}"></span>{{ $s['name'] }}</span>
                @endforeach
            </figcaption>
        @endif
    </figure>
@endif

@php
    $d = $this->data();
    // SOW 2.16: someone who can see reports but not players (figures only) sees no names or emails here.
    $people = \App\Support\Roles::allows('players');
    $m = fn ($p) => $p === null ? '—' : ($p < 0 ? '−' : '').'£'.number_format(abs($p) / 100, 2);
    $pct = fn ($v) => $v === null ? '—' : $v.'%';
    $delta = function ($now, $before) { if (! $before) return null; $c = round(($now - $before) * 100 / abs($before), 1); return ($c >= 0 ? '+' : '').$c.'%'; };
    $k = 'display:flex;flex-wrap:wrap;gap:12px';
    $tile = 'flex:1 1 170px;padding:12px 14px;border:1px solid rgba(127,127,127,.25);border-radius:10px';
    $lab = 'opacity:.65;font-size:12px';
    $big = 'font-size:22px;font-weight:700';
    $th = 'text-align:left;opacity:.65;font-weight:600;padding:6px 8px 6px 0';
    $td = 'padding:6px 8px 6px 0;border-top:1px solid rgba(127,127,127,.2)';
@endphp
<x-filament-panels::page>
    {{-- Amendment 3: near real time. The figures refresh every minute and say when they were worked out. --}}
    <div wire:poll.60s style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;justify-content:space-between;{{ $lab }}">
        <span data-testid="as-of">Live figures · updated {{ now('Europe/London')->format('H:i:s') }} UK time · refreshes every minute</span>
@if ($people)
        <form method="get" action="/admin/users" style="display:flex;gap:6px">
            <input name="tableSearch" placeholder="Find a player (email or name)" aria-label="Find a player" style="border-radius:8px;padding:6px 10px;background:transparent;border:1px solid rgba(127,127,127,.4)">
        </form>
        @endif
        <form method="get" action="/admin/orders" style="display:flex;gap:6px">
            <input name="tableSearch" placeholder="Find an order (CP-…)" aria-label="Find an order" style="border-radius:8px;padding:6px 10px;background:transparent;border:1px solid rgba(127,127,127,.4)">
        </form>
    </div>
    <div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;justify-content:space-between">
        <div style="display:flex;flex-wrap:wrap;gap:6px">
            @foreach (['overview' => 'Overview', 'competitions' => 'Competitions', 'finished' => 'Finished', 'customers' => 'Customers', 'marketing' => 'Marketing', 'operations' => 'Operations', 'detail' => 'Detailed Reports'] as $key => $label)
                <x-filament::button size="sm" :color="$tab === $key ? 'primary' : 'gray'" wire:click="$set('tab', '{{ $key }}')">{{ $label }}</x-filament::button>
            @endforeach
        </div>
        <div style="display:flex;gap:8px;align-items:center">
            <select wire:model.live="period" aria-label="Period" style="border-radius:8px;padding:6px 10px;background:transparent;border:1px solid rgba(127,127,127,.4)">
                @foreach (\App\Services\Reports::PERIODS as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
            </select>
            <x-filament::button size="sm" color="gray" tag="a" :href="route('admin.reports.export', ['what' => 'orders', 'format' => 'xlsx', 'period' => $period])">Excel</x-filament::button>
            <x-filament::button size="sm" color="gray" tag="a" :href="route('admin.reports.export', ['what' => 'orders', 'format' => 'csv', 'period' => $period])">CSV</x-filament::button>
            <x-filament::button size="sm" color="gray" tag="a" :href="route('admin.reports.print', ['period' => $period, 'pdf' => 1])">PDF</x-filament::button>
            <x-filament::button size="sm" color="gray" tag="a" target="_blank" :href="route('admin.reports.print', ['period' => $period])">Print</x-filament::button>
            <x-filament::button size="sm" color="gray" tag="a" :href="route('admin.reports.export', ['what' => 'daily', 'format' => 'csv', 'period' => $period])">Daily totals (accounts)</x-filament::button>
            <x-filament::button size="sm" color="gray" tag="a" :href="route('admin.reports.export', ['what' => 'journal', 'format' => 'csv', 'period' => $period])">Journal (accounts)</x-filament::button>
        </div>
    </div>

    @if ($tab === 'overview')
        @php($c = $d['company'])
        @php($p = $d['previous'])
        @php($h = $d['headline'])
        @if ($d['urgent'])
            <x-filament::section heading="Needs Someone Now">
                <div style="{{ $k }}">
                    @foreach ($d['urgent'] as $u)
                        <a href="{{ $u['url'] }}" style="{{ $tile }};text-decoration:none"><div style="{{ $lab }}">{{ $u['label'] }}</div><div style="{{ $big }}">{{ number_format($u['count']) }}</div></a>
                    @endforeach
                </div>
            </x-filament::section>
        @endif
        <x-filament::section heading="Sales">
            <div style="{{ $k }}">
                @foreach (['today' => 'Today', 'week' => 'Last 7 days', 'month' => 'Last 30 days', 'year' => 'Last 12 months', 'all' => 'All time'] as $key => $label)
                    <div style="{{ $tile }}"><div style="{{ $lab }}">{{ $label }}</div><div style="{{ $big }}">{{ $m($h[$key]) }}</div></div>
                @endforeach
                <div style="{{ $tile }}"><div style="{{ $lab }}">This month against target</div><div style="{{ $big }}">{{ $h['target'] ? $pct($h['targetPct']) : 'No target' }}</div><div style="{{ $lab }}">{{ $m($h['thisMonth']) }}{{ $h['target'] ? ' of '.$m($h['target']) : ' · set one in Settings' }}</div></div>
            </div>
        </x-filament::section>
        <x-filament::section :heading="'Company · '.\App\Services\Reports::PERIODS[$period]" description="Against the previous period of the same length.">
            <div style="{{ $k }}">
                @foreach ([['Gross sales', 'grossSales'], ['Net revenue', 'netRevenue'], ['Gross profit', 'grossProfit'], ['Costs', 'totalCosts'], ['Profit', 'profit'], ['Discounts', 'discounts'], ['Refunds', 'refunds'], ['Memberships', 'membershipRevenue']] as [$label, $key])
                    <div style="{{ $tile }}"><div style="{{ $lab }}">{{ $label }}</div><div style="{{ $big }}">{{ $m($c[$key]) }}</div><div style="{{ $lab }}">{{ $delta($c[$key], $p[$key]) ?? 'no earlier figure' }}</div></div>
                @endforeach
                <div style="{{ $tile }}"><div style="{{ $lab }}">Margin</div><div style="{{ $big }}">{{ $pct($c['marginPct']) }}</div><div style="{{ $lab }}">was {{ $pct($p['marginPct']) }}</div></div>
                <div style="{{ $tile }}"><div style="{{ $lab }}">Revenue per entry</div><div style="{{ $big }}">{{ $m($c['effectivePerTicket']) }}</div><div style="{{ $lab }}">paid, free and bonus entries</div></div>
                <div style="{{ $tile }}"><div style="{{ $lab }}">VAT</div><div style="{{ $big }}">{{ $c['vatPct'] ? $m($c['vat']) : 'None' }}</div><div style="{{ $lab }}">{{ $c['vatPct'] ? $c['vatPct'].'% included in prices' : 'set a rate in Settings if registered' }}</div></div>
            </div>
            <x-report-chart type="bar" label="This period against the previous period" data-testid="chart-company" style="margin-top:14px" :height="180"
                :labels="['Gross sales', 'Net revenue', 'Gross profit', 'Costs', 'Profit']"
                :series="[['name' => 'This period', 'values' => [$c['grossSales'], $c['netRevenue'], $c['grossProfit'], $c['totalCosts'], $c['profit']]],
                          ['name' => 'Previous period', 'values' => [$p['grossSales'], $p['netRevenue'], $p['grossProfit'], $p['totalCosts'], $p['profit']]]]" />
            <div style="{{ $lab }};margin-top:8px">These are actual results for the period. Forecasts are on the Competitions tab and in the At Risk list.</div>
            @if ($c['missingCosts'])
                <div style="margin-top:12px;padding:10px 12px;border:1px solid rgba(245,158,11,.5);border-radius:10px" data-testid="missing-costs">
                    <b>Costs not recorded yet</b>: the profit above leaves these out.
                    <ul style="margin:6px 0 0 18px;list-style:disc">@foreach ($c['missingCosts'] as $mc)<li>{{ $mc }}</li>@endforeach</ul>
                </div>
            @endif
        </x-filament::section>
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(300px,1fr));gap:16px">
            <x-filament::section heading="Entries">
                <table style="width:100%;font-size:14px;border-collapse:collapse" data-testid="entries">@foreach ($c['entries'] as $label => $n)<tr><td style="{{ $td }}">{{ $label }}</td><td style="{{ $td }};text-align:right">{{ number_format($n) }}</td></tr>@endforeach
                    @foreach ($c['entryDetail'] as $label => $n)<tr><td style="{{ $td }};padding-left:14px;opacity:.8">of which: {{ $label }}</td><td style="{{ $td }};text-align:right;opacity:.8">{{ number_format($n) }}</td></tr>@endforeach</table>
            </x-filament::section>
            <x-filament::section heading="Costs" description="Payment fees are estimated; entered costs are marked actual, estimated or forecast.">
                <x-report-chart type="hbar" label="Costs by type" data-testid="chart-costs" :width="440" :labels="array_keys($c['costs'])" :series="[['name' => 'Costs', 'values' => array_values($c['costs'])]]" />
                <table style="width:100%;font-size:14px;border-collapse:collapse">@foreach ($c['costs'] as $label => $n)<tr><td style="{{ $td }}">{{ $label }}</td><td style="{{ $td }};text-align:right">{{ $m($n) }}</td></tr>@endforeach
                    <tr><td style="{{ $td }}">of which actual / estimated / forecast</td><td style="{{ $td }};text-align:right">{{ $m($c['costBasis']['actual']) }} / {{ $m($c['costBasis']['estimated']) }} / {{ $m($c['costBasis']['forecast']) }}</td></tr></table>
            </x-filament::section>
        </div>
        <x-filament::section heading="Sales Trend">
            @php($choices = $this->trendChoices())
            @php($trendTitle = $trendFor ? ($choices[$trendFor] ?? \App\Models\Competition::query()->whereKey($trendFor)->value('title')) : null)
            <div style="display:flex;gap:6px;margin-bottom:10px;flex-wrap:wrap;align-items:center">
                @foreach (['hour' => 'Hourly', 'day' => 'Daily', 'week' => 'Weekly'] as $key => $label)
                    <x-filament::button size="xs" :color="$trend === $key ? 'primary' : 'gray'" wire:click="$set('trend', '{{ $key }}')">{{ $label }}</x-filament::button>
                @endforeach
                <select wire:model.live="trendFor" aria-label="Sales trend for" style="border-radius:8px;padding:4px 8px;background:transparent;border:1px solid rgba(127,127,127,.4);font-size:13px;max-width:280px">
                    <option value="">Every competition</option>
                    @foreach ($choices as $id => $title)<option value="{{ $id }}">{{ $title }}</option>@endforeach
                </select>
            </div>
            <x-report-chart type="bar" :label="'Sales trend'.($trendTitle ? ': '.$trendTitle : '')" data-testid="chart-trend" :labels="array_keys($d['trend'])" :series="[['name' => 'Sales', 'values' => array_values($d['trend'])]]" />
            <div style="{{ $lab }}">{{ $trendTitle ? 'Ticket sales for '.$trendTitle : 'Paid ticket orders' }}, UK time. Hover a bar for its figure.</div>
        </x-filament::section>
        @if ($d['atRisk']->isNotEmpty())
            <x-filament::section heading="At Risk" description="Forecast to finish below break-even at the current sales speed.">
                <table style="width:100%;font-size:14px;border-collapse:collapse"><tr><th style="{{ $th }}">Competition</th><th style="{{ $th }}">Forecast sold</th><th style="{{ $th }}">Break-even</th><th style="{{ $th }}">Forecast profit</th></tr>
                @foreach ($d['atRisk'] as $r)<tr><td style="{{ $td }}">{{ $r['title'] }}</td><td style="{{ $td }}">{{ number_format($r['forecastSold']) }} ({{ $r['forecastPct'] }}%)</td><td style="{{ $td }}">{{ number_format($r['breakEvenTickets']) }} tickets</td><td style="{{ $td }}">{{ $m($r['forecastProfit']) }}</td></tr>@endforeach
                </table>
            </x-filament::section>
        @endif
        @if ($d['performers']['best'])
            <x-filament::section heading="Best and Worst Performers" :description="'Finished competitions, '.\App\Services\Reports::PERIODS[$period].', by profit after prizes, fees and their own costs.'">
                <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:16px" data-testid="performers">
                    @foreach (['best' => 'Best', 'worst' => 'Worst'] as $key => $label)
                        <table style="width:100%;font-size:14px;border-collapse:collapse"><tr><th style="{{ $th }}">{{ $label }}</th><th style="{{ $th }}">Profit</th><th style="{{ $th }}">Margin</th></tr>
                        @forelse ($d['performers'][$key] as $r)<tr><td style="{{ $td }}">{{ $r['title'] }}</td><td style="{{ $td }};{{ $r['profit'] < 0 ? 'color:#ef4444' : '' }}">{{ $m($r['profit']) }}</td><td style="{{ $td }}">{{ $pct($r['marginPct']) }}</td></tr>
                        @empty <tr><td style="{{ $td }}" colspan="3">Not enough finished competitions yet.</td></tr> @endforelse</table>
                    @endforeach
                </div>
            </x-filament::section>
        @endif
    @elseif ($tab === 'competitions')
        <x-filament::section heading="Competitions" :description="'Live, upcoming and closed in the last 14 days. Forecasts use the last 24 hours’ sales speed. Pace compares tickets sold with the saved plan (Profit Planner → Save as plan). For target margin: tickets needed at today’s revenue per ticket for a '.\App\Models\Setting::int('pricing_target_margin_pct').'% margin, and the average price the rest of the forecast sales would need. To try a different price, prize or promotion, load the competition into the Profit Planner.'">
            @php($chartRows = $d['competitions']->take(12))
            @if ($chartRows->isNotEmpty())
                <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(340px,1fr));gap:16px" data-testid="competition-charts">
                    <x-report-chart type="bar" label="Sold now against the forecast at the close" :money="false" suffix="%" data-testid="chart-sell-through" :width="440"
                        :labels="$chartRows->pluck('title')->all()" :series="array_merge([['name' => 'Sold now', 'values' => $chartRows->pluck('soldPct')->all()], ['name' => 'Forecast at close', 'values' => $chartRows->pluck('forecastPct')->all()]],
                            $chartRows->contains(fn ($r) => $r['plan']) ? [['name' => 'Plan by now', 'values' => $chartRows->map(fn ($r) => $r['plan'] && $r['max'] ? round($r['plan']['soldByNow'] * 100 / $r['max'], 1) : null)->all()]] : [])" />
                    <x-report-chart type="bar" label="Profit so far against forecast profit" data-testid="chart-profit" :width="440"
                        :labels="$chartRows->pluck('title')->all()" :series="array_merge([['name' => 'Profit so far', 'values' => $chartRows->pluck('profitSoFar')->all()], ['name' => 'Forecast profit', 'values' => $chartRows->pluck('forecastProfit')->all()]],
                            $chartRows->contains(fn ($r) => $r['plan']) ? [['name' => 'Planned profit', 'values' => $chartRows->map(fn ($r) => $r['plan']['expectedProfit'] ?? null)->all()]] : [])" />
                </div>
                @if ($d['competitions']->count() > 12)<div style="{{ $lab }};margin-bottom:8px">The graphs show the first 12; every competition is in the table.</div>@endif
            @endif
            <div style="overflow-x:auto"><table style="width:100%;font-size:13px;border-collapse:collapse;min-width:980px">
                <tr>@foreach (['Competition', 'Status', 'Sold', 'Left', 'Revenue', 'Per entry', 'Tickets/hour', 'Forecast sold', 'Sell-out', 'Forecast revenue', 'Prize cost', 'Donation (forecast)', 'Break-even', 'Profit so far', 'Forecast profit', 'Pace vs plan', 'Forecast vs plan', 'For target margin'] as $h)<th style="{{ $th }}">{{ $h }}</th>@endforeach</tr>
                @forelse ($d['competitions'] as $r)
                    <tr style="{{ $r['atRisk'] ? 'background:rgba(239,68,68,.08)' : '' }}">
                        <td style="{{ $td }}"><a href="{{ \App\Filament\Resources\Competitions\CompetitionResource::getUrl('edit', ['record' => $r['id']]) }}" style="text-decoration:underline">{{ $r['title'] }}</a></td><td style="{{ $td }}">{{ str_replace('_', ' ', $r['status']) }}</td>
                        <td style="{{ $td }}">{{ number_format($r['sold']) }} / {{ number_format($r['max']) }} ({{ $r['soldPct'] }}%)</td><td style="{{ $td }}">{{ number_format($r['left']) }}</td><td style="{{ $td }}">{{ $m($r['revenue']) }}</td><td style="{{ $td }}">{{ $m($r['effectivePerTicket']) }}</td>
                        <td style="{{ $td }}">{{ $r['perHour'] }}</td><td style="{{ $td }}">{{ $r['forecastPct'] }}%</td>
                        <td style="{{ $td }}">{{ $r['sellOutAt'] ? $r['sellOutAt']->timezone('Europe/London')->format('j M H:i') : '—' }}</td>
                        <td style="{{ $td }}">{{ $m($r['forecastRevenue']) }}</td><td style="{{ $td }}">{{ $m($r['prizeCost']) }}</td>
                        <td style="{{ $td }}">{{ $r['forecastDonation'] ? $m($r['donation']).' ('.$m($r['forecastDonation']).')' : '—' }}</td>
                        <td style="{{ $td }}">{{ $r['breakEvenTickets'] !== null ? number_format($r['breakEvenTickets']) : '—' }}</td>
                        <td style="{{ $td }}">{{ $m($r['profitSoFar']) }}</td><td style="{{ $td }}">{{ $m($r['forecastProfit']) }}</td>
                        <td style="{{ $td }}">{{ $r['plan'] ? $pct($r['plan']['pacePct']) : 'No plan' }}</td>
                        <td style="{{ $td }};{{ ($r['plan']['forecastVsPlanProfit'] ?? 0) < 0 ? 'color:#ef4444' : '' }}">{{ $r['plan'] ? $m($r['plan']['forecastVsPlanProfit']) : '—' }}</td>
                        <td style="{{ $td }}" data-testid="target">{{ $r['target']['reachable'] ? number_format($r['target']['tickets']).' tickets' : 'Not at this price' }}{{ $r['target']['priceForRest'] !== null ? ' · rest at '.$m($r['target']['priceForRest']) : '' }}</td>
                    </tr>
                @empty <tr><td style="{{ $td }}" colspan="18">No competitions yet.</td></tr>
                @endforelse
            </table></div>
            <h3 style="margin:16px 0 6px;font-weight:600">Profit At Each Sell-Through</h3>
            @if ($d['competitions']->isNotEmpty())
                <x-report-chart type="line" label="Profit at each sell-through" data-testid="chart-scenarios" :labels="['30%', '40%', '50%', '60%', '70%', '80%', '90%', '100%']"
                    :series="$d['competitions']->take(6)->map(fn ($r) => ['name' => $r['title'], 'values' => array_values($r['scenarios'])])->all()" />
                @if ($d['competitions']->count() > 6)<div style="{{ $lab }};margin-bottom:8px">The graph shows the first six; every competition is in the table.</div>@endif
            @endif
            <div style="overflow-x:auto"><table style="width:100%;font-size:13px;border-collapse:collapse;min-width:760px" data-testid="scenarios">
                <tr><th style="{{ $th }}">Competition</th>@foreach ([30, 40, 50, 60, 70, 80, 90, 100] as $s)<th style="{{ $th }}">{{ $s }}%</th>@endforeach</tr>
                @foreach ($d['competitions'] as $r)<tr><td style="{{ $td }}">{{ $r['title'] }}</td>@foreach ($r['scenarios'] as $v)<td style="{{ $td }};{{ $v < 0 ? 'color:#ef4444' : '' }}">{{ $m($v) }}</td>@endforeach</tr>@endforeach
            </table></div>
            <div style="margin-top:10px"><x-filament::button size="sm" color="gray" tag="a" :href="route('admin.reports.export', ['what' => 'competitions', 'format' => 'xlsx', 'period' => $period])">Export to Excel</x-filament::button></div>
        </x-filament::section>
    @elseif ($tab === 'finished')
        <x-filament::section heading="Finished Competitions" :description="'Closed in: '.\App\Services\Reports::PERIODS[$period].'. Choose All time to review any earlier competition. Costs: prizes (instant wins as actually won), estimated payment fees and costs entered against the competition.'">
            @php($fin = collect($d['finished'])->take(12)->reverse()->values())
            @if ($fin->isNotEmpty())
                <x-report-chart type="bar" label="Revenue, costs and profit for each finished competition" data-testid="chart-finished" :labels="$fin->pluck('title')->all()"
                    :series="[['name' => 'Revenue', 'values' => $fin->pluck('revenue')->all()],
                              ['name' => 'Costs', 'values' => $fin->map(fn ($r) => $r['prizes'] + $r['fees'] + $r['otherCosts'] + $r['donation'])->all()],
                              ['name' => 'Profit', 'values' => $fin->pluck('profit')->all()]]" />
                <x-report-chart type="line" label="Margin of each finished competition" :money="false" suffix="%" data-testid="chart-finished-margin" :height="160" :labels="$fin->pluck('title')->all()"
                    :series="[['name' => 'Margin', 'values' => $fin->pluck('marginPct')->all()]]" />
                @if (count($d['finished']) > 12)<div style="{{ $lab }};margin-bottom:8px">The graphs show the latest 12; every competition is in the table.</div>@endif
            @endif
            <div style="overflow-x:auto"><table style="width:100%;font-size:13px;border-collapse:collapse;min-width:1100px" data-testid="finished">
                <tr>@foreach (['Competition', 'Closed', 'Sold', 'Revenue', 'Prizes', 'Fees', 'Other costs', 'Donation', 'Gross profit', 'Profit', 'Margin', 'Against plan', 'Margin vs earlier'] as $h)<th style="{{ $th }}">{{ $h }}</th>@endforeach</tr>
                @forelse ($d['finished'] as $r)
                    <tr>
                        <td style="{{ $td }}"><a href="{{ \App\Filament\Resources\Competitions\CompetitionResource::getUrl('edit', ['record' => $r['id']]) }}" style="text-decoration:underline">{{ $r['title'] }}</a></td>
                        <td style="{{ $td }}">{{ $r['closedAt']->timezone('Europe/London')->format('j M Y') }}</td><td style="{{ $td }}">{{ number_format($r['sold']) }} ({{ $r['soldPct'] }}%)</td>
                        <td style="{{ $td }}">{{ $m($r['revenue']) }}</td><td style="{{ $td }}">{{ $m($r['prizes']) }}</td><td style="{{ $td }}">{{ $m($r['fees']) }}</td><td style="{{ $td }}">{{ $m($r['otherCosts']) }}</td><td style="{{ $td }}">{{ $m($r['donation']) }}</td>
                        <td style="{{ $td }}">{{ $m($r['grossProfit']) }}</td><td style="{{ $td }};{{ $r['profit'] < 0 ? 'color:#ef4444' : '' }}">{{ $m($r['profit']) }}</td><td style="{{ $td }}">{{ $pct($r['marginPct']) }}</td>
                        <td style="{{ $td }}">{{ $r['vsPlan'] !== null ? $m($r['vsPlan']) : 'No plan' }}</td>
                        <td style="{{ $td }}">{{ $r['vsEarlierPts'] !== null ? ($r['vsEarlierPts'] >= 0 ? '+' : '').$r['vsEarlierPts'].' pts (avg '.$r['avgEarlierMarginPct'].'%)' : 'First of its kind' }}</td>
                    </tr>
                @empty <tr><td style="{{ $td }}" colspan="13">No competitions finished in this period.</td></tr>
                @endforelse
            </table></div>
            <div style="margin-top:10px;display:flex;gap:8px"><x-filament::button size="sm" color="gray" tag="a" :href="route('admin.reports.export', ['what' => 'finished', 'format' => 'xlsx', 'period' => $period])">Export to Excel</x-filament::button>
                <x-filament::button size="sm" color="gray" tag="a" :href="route('admin.reports.export', ['what' => 'finished', 'format' => 'pdf', 'period' => $period])">PDF</x-filament::button></div>
        </x-filament::section>
    @elseif ($tab === 'customers')
        @php($c = $d['customers'])
        <x-filament::section heading="Customers">
            <div style="{{ $k }}">
                @foreach ([['Registered', number_format($c['registered'])], ['New', number_format($c['new'])], ['Active (bought)', number_format($c['active'])], ['Repeat (2+ orders)', number_format($c['repeat'])], ['Inactive 30 days', number_format($c['inactive'])], ['Average order', $m($c['aov'])], ['Lifetime value', $m($c['ltv'])], ['Retention', $pct($c['retentionPct'])], ['Repeat purchase rate', $pct($c['repeatPct'])]] as [$label, $v])
                    <div style="{{ $tile }}"><div style="{{ $lab }}">{{ $label }}</div><div style="{{ $big }}">{{ $v }}</div></div>
                @endforeach
            </div>
        </x-filament::section>
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(300px,1fr));gap:16px" data-testid="customer-detail">
            <x-filament::section heading="Purchase Frequency" :description="'Orders per buyer in the period: '.($c['ordersPerBuyer'] ?? '—')">
                <x-report-chart type="bar" label="Purchase frequency" :money="false" data-testid="chart-frequency" :height="160" :labels="array_keys($c['frequency'])" :series="[['name' => 'Buyers', 'values' => array_values($c['frequency'])]]" />
                <table style="width:100%;font-size:14px;border-collapse:collapse">@foreach ($c['frequency'] as $label => $n)<tr><td style="{{ $td }}">{{ $label }}</td><td style="{{ $td }};text-align:right">{{ number_format($n) }}</td></tr>@endforeach</table>
            </x-filament::section>
            <x-filament::section heading="Since Their Last Order" description="Players who have bought before.">
                <x-report-chart type="bar" label="Time since their last order" :money="false" data-testid="chart-lapsed" :height="160" :labels="array_keys($c['lapsed'])" :series="[['name' => 'Players', 'values' => array_values($c['lapsed'])]]" />
                <table style="width:100%;font-size:14px;border-collapse:collapse">@foreach ($c['lapsed'] as $label => $n)<tr><td style="{{ $td }}">{{ $label }}</td><td style="{{ $td }};text-align:right">{{ number_format($n) }}</td></tr>@endforeach</table>
            </x-filament::section>
            <x-filament::section heading="Referrals">
                <table style="width:100%;font-size:14px;border-collapse:collapse"><tr><td style="{{ $td }}">Friends who joined</td><td style="{{ $td }};text-align:right">{{ number_format($c['referralsJoined']) }}</td></tr><tr><td style="{{ $td }}">Referrals rewarded</td><td style="{{ $td }};text-align:right">{{ number_format($c['referralsQualified']) }}</td></tr></table>
            </x-filament::section>
        </div>
        <x-filament::section heading="Preferred Prize Categories" description="By the competition's tags. A player can count in more than one.">
            <table style="width:100%;font-size:14px;border-collapse:collapse"><tr>@foreach (['Category', 'Revenue', 'Entries', 'Buyers'] as $h)<th style="{{ $th }}">{{ $h }}</th>@endforeach</tr>
            @forelse ($c['categories'] as $cat => $r)<tr><td style="{{ $td }}">{{ $cat }}</td><td style="{{ $td }}">{{ $m($r['revenue']) }}</td><td style="{{ $td }}">{{ number_format($r['entries']) }}</td><td style="{{ $td }}">{{ number_format($r['buyers']) }}</td></tr>
            @empty <tr><td style="{{ $td }}" colspan="4">No sales in this period.</td></tr> @endforelse</table>
        </x-filament::section>
        <x-filament::section heading="High-Value Players" description="The ten biggest spenders in the period (real money).">
            <table style="width:100%;font-size:14px;border-collapse:collapse"><tr>@foreach (['Player', 'Orders', 'Spend'] as $h)<th style="{{ $th }}">{{ $h }}</th>@endforeach</tr>
            @forelse ($c['topPlayers'] as $r)<tr><td style="{{ $td }}">@if ($people)<a href="{{ \App\Filament\Resources\Users\UserResource::getUrl('edit', ['record' => $r['id']]) }}" style="text-decoration:underline">{{ $r['name'] ?: $r['email'] }}</a>@else Player {{ $loop->iteration }}@endif</td><td style="{{ $td }}">{{ $r['orders'] }}</td><td style="{{ $td }}">{{ $m($r['spend']) }}</td></tr>
            @empty <tr><td style="{{ $td }}" colspan="3">No sales in this period.</td></tr> @endforelse</table>
        </x-filament::section>
        <x-filament::section heading="Cohorts" description="Players by the month they joined, and the share who bought in each month after.">
            <table style="width:100%;font-size:13px;border-collapse:collapse"><tr><th style="{{ $th }}">Joined</th><th style="{{ $th }}">Players</th>@for ($i = 0; $i < 6; $i++)<th style="{{ $th }}">Month {{ $i }}</th>@endfor</tr>
            @foreach ($d['cohorts'] as $row)<tr><td style="{{ $td }}">{{ $row['cohort'] }}</td><td style="{{ $td }}">{{ $row['players'] }}</td>@for ($i = 0; $i < 6; $i++)<td style="{{ $td }}">{{ isset($row['months'][$i]) ? $pct($row['months'][$i]) : '' }}</td>@endfor</tr>@endforeach
            </table>
@if ($people || \App\Support\Roles::allows('marketing'))
            <div style="margin-top:10px"><x-filament::button size="sm" color="gray" tag="a" :href="route('admin.reports.export', ['what' => 'segments', 'format' => 'csv', 'period' => $period])">Export customer segments (CSV)</x-filament::button></div>
            @endif
        </x-filament::section>
    @elseif ($tab === 'marketing')
        @php($mk = $d['marketing'])
        <x-filament::section heading="Marketing" description="Spend comes from Costs (category Marketing, with its channel). Revenue and new customers come from each order’s channel, for visitors who accepted cookies.">
            <div style="{{ $k }}">
                @foreach ([['Spend', $m($mk['spend'])], ['Revenue', $m($mk['revenue'])], ['Return on ad spend', $mk['roas'] !== null ? $mk['roas'].'x' : '—'], ['New customers', number_format($mk['newCustomers'])], ['Cost per new customer', $m($mk['cpa'])]] as [$label, $v])
                    <div style="{{ $tile }}"><div style="{{ $lab }}">{{ $label }}</div><div style="{{ $big }}">{{ $v }}</div></div>
                @endforeach
            </div>
            <table style="width:100%;font-size:14px;border-collapse:collapse;margin-top:12px"><tr>@foreach (['Channel', 'Spend', 'Revenue', 'ROAS', 'New customers', 'Cost per new customer', 'Checkout conversion', 'Profit'] as $h)<th style="{{ $th }}">{{ $h }}</th>@endforeach</tr>
            @forelse ($mk['rows'] as $r)<tr><td style="{{ $td }}">{{ $r['channel'] }}</td><td style="{{ $td }}">{{ $m($r['spend']) }}</td><td style="{{ $td }}">{{ $m($r['revenue']) }}</td><td style="{{ $td }}">{{ $r['roas'] !== null ? $r['roas'].'x' : '—' }}</td><td style="{{ $td }}">{{ $r['newCustomers'] }}</td><td style="{{ $td }}">{{ $m($r['cpa']) }}</td><td style="{{ $td }}">{{ $pct($r['conversionPct']) }}</td><td style="{{ $td }};{{ $r['profit'] < 0 ? 'color:#ef4444' : '' }}">{{ $m($r['profit']) }}</td></tr>
            @empty <tr><td style="{{ $td }}" colspan="8">No data for this period yet.</td></tr> @endforelse
            </table>
        </x-filament::section>
    @elseif ($tab === 'operations')
        @php($o = $d['operations'])
        <x-filament::section heading="Operations">
            <div style="{{ $k }}">
                @foreach ([['Failed payments', $o['failedPayments']], ['Unpaid orders', $o['pendingOrders']], ['Orders to check', $o['needsAttention']], ['Prizes to send', $o['prizesToSend']], ['Instant wins awarded', $o['instantAwarded']], ['Instant wins left', $o['instantRemaining']], ['Open disputes', $o['openDisputes']], ['Referrals to review', $o['referralsToReview']]] as [$label, $v])
                    <div style="{{ $tile }}"><div style="{{ $lab }}">{{ $label }}</div><div style="{{ $big }}">{{ number_format($v) }}</div></div>
                @endforeach
            </div>
            <div style="{{ $k }};margin-top:12px">
                @foreach ([['Open complaints', $o['complaints']], ['Unanswered messages', $o['unansweredMessages']], ['System errors (24 hours)', $o['systemErrors']]] as [$label, $v])
                    <div style="{{ $tile }}"><div style="{{ $lab }}">{{ $label }}</div><div style="{{ $big }}">{{ number_format($v) }}</div></div>
                @endforeach
            </div>
            @if ($o['urgent'])
                <h3 style="margin:16px 0 6px;font-weight:600">Urgent Tasks</h3>
                <ul style="margin:0 0 0 18px;list-style:disc">@foreach ($o['urgent'] as $u)<li><a href="{{ $u['url'] }}" style="text-decoration:underline">{{ $u['label'] }}: {{ $u['count'] }}</a></li>@endforeach</ul>
            @endif
            <h3 style="margin:16px 0 6px;font-weight:600">Unusual activity</h3>
            @if ($o['busyIps']) <table style="font-size:14px;border-collapse:collapse"><tr><th style="{{ $th }}">IP address</th><th style="{{ $th }}">Orders in the last hour</th></tr>@foreach ($o['busyIps'] as $ip => $n)<tr><td style="{{ $td }}">{{ $ip }}</td><td style="{{ $td }}">{{ $n }}</td></tr>@endforeach</table>
            @else <p style="{{ $lab }}">Nothing unusual in the last hour.</p> @endif
        </x-filament::section>
    @else
        <x-filament::section heading="Checkout and Conversion Tools" description="Revenue from lines added by each tool (SOW 2.18). Profit at the period’s margin.">
            @php($margin = app(\App\Services\Reports::class)->company(...array_slice(app(\App\Services\Reports::class)->range($period), 0, 2))['marginPct'])
            <table style="width:100%;font-size:14px;border-collapse:collapse"><tr>@foreach (['Tool', 'Orders', 'Revenue', 'Estimated profit'] as $h)<th style="{{ $th }}">{{ $h }}</th>@endforeach</tr>
            @forelse ($d['tools'] as $t)<tr><td style="{{ $td }}">{{ ['upsell' => 'Upsell at checkout', 'repeat' => 'Buy again', 'recovery' => 'Abandoned checkout reminder', 'recommendation' => 'Recommendations'][$t['via']] ?? $t['via'] }}</td><td style="{{ $td }}">{{ $t['orders'] }}</td><td style="{{ $td }}">{{ $m($t['revenue']) }}</td><td style="{{ $td }}">{{ $margin !== null ? $m((int) round($t['revenue'] * $margin / 100)) : '—' }}</td></tr>
            @empty <tr><td style="{{ $td }}" colspan="4">Nothing yet.</td></tr> @endforelse</table>
            <p style="{{ $lab }};margin-top:8px">A/B test results are under Marketing → A/B Tests.</p>
        </x-filament::section>
        <x-filament::section heading="Instant Wins by Game">
            <table style="width:100%;font-size:14px;border-collapse:collapse"><tr>@foreach (['Game', 'Plays', 'Winners', 'Prizes paid', 'Prizes left', 'Revenue', 'Profit'] as $h)<th style="{{ $th }}">{{ $h }}</th>@endforeach</tr>
            @forelse ($d['instant'] as $r)<tr><td style="{{ $td }}">{{ str_replace('_', ' ', $r['game']) }}</td><td style="{{ $td }}">{{ number_format($r['plays']) }}</td><td style="{{ $td }}">{{ number_format($r['winners']) }}</td><td style="{{ $td }}">{{ $m($r['prizesPaid']) }}</td><td style="{{ $td }}">{{ $m($r['prizesLeft']) }}</td><td style="{{ $td }}">{{ $m($r['revenue']) }}</td><td style="{{ $td }}">{{ $m($r['profit']) }}</td></tr>
            @empty <tr><td style="{{ $td }}" colspan="7">No instant wins yet.</td></tr> @endforelse</table>
        </x-filament::section>
        @php($pr = $d['promotions'])
        <x-filament::section heading="Promotions and Bundles" :description="$pr['budgetPct'] ? 'Promotional budget: '.$pr['budgetPct'].'% of revenue'.($pr['overBudget'] ? ' — over budget' : '') : 'Set a promotional budget in Settings to be alerted when it’s passed.'">
            <div style="{{ $k }}">
                @foreach ([['Bundle free tickets', number_format($pr['bundleFreeTickets'])], ['Bonus tickets', number_format($pr['bonusTickets'])], ['Their value at ticket price', $m($pr['bundleAndBonusValue'])], ['Voucher entries value', $m($pr['voucherValue'])], ['Promo code discounts', $m($pr['promoCodeDiscounts'])], ['Bonus credit spent', $m($pr['bonusCreditSpent'])], ['Promotional cost', $m($pr['promoCost'])], ['% of revenue', $pct($pr['promoPctOfRevenue'])]] as [$label, $v])
                    <div style="{{ $tile }}"><div style="{{ $lab }}">{{ $label }}</div><div style="{{ $big }}">{{ $v }}</div></div>
                @endforeach
            </div>
        </x-filament::section>
        @php($pg = $d['programmes'])
        <x-filament::section heading="Loyalty, Memberships and Referrals">
            <div style="{{ $k }}">
                @foreach ([['Points issued', number_format($pg['pointsIssued'])], ['Points redeemed', number_format($pg['pointsRedeemed'])], ['Points outstanding', number_format($pg['pointsOutstanding'])], ['Loyalty credit given', $m($pg['loyaltyCreditGiven'])], ['Active members', number_format($pg['activeMembers'])], ['Monthly membership revenue', $m($pg['mrr'])], ['Memberships started / ended', $pg['membershipsStarted'].' / '.$pg['membershipsEnded']], ['Membership credit given', $m($pg['membershipPerksCredit'])], ['Referrals rewarded', number_format($pg['referralsRewarded'])], ['Referral credit given', $m($pg['referralCredit'])], ['Referral free entries', number_format($pg['referralTickets'])]] as [$label, $v])
                    <div style="{{ $tile }}"><div style="{{ $lab }}">{{ $label }}</div><div style="{{ $big }}">{{ $v }}</div></div>
                @endforeach
            </div>
        </x-filament::section>
        @php($f = $d['finance'])
        <x-filament::section heading="Finance" description="Upload settlement reports under Reports → Reconciliation to match payments against orders.">
            <div style="{{ $k }}">
                @foreach ([['Taken by card', $m($f['cardTaken'])], ['Settled by the provider', $m($f['settled'])], ['Unmatched settlement lines', number_format($f['unmatched'])], ['Refunds', $m($f['refunds'])], ['Chargebacks', number_format($f['chargebacks'])], ['Chargebacks lost', $m($f['chargebacksLost'])], ['Players’ cash balances', $m($f['walletCash'])], ['Players’ winnings', $m($f['walletWinnings'])], ['Bonus credit outstanding', $m($f['walletBonus'])], ['Prizes to send', number_format($f['prizesToSend'])]] as [$label, $v])
                    <div style="{{ $tile }}"><div style="{{ $lab }}">{{ $label }}</div><div style="{{ $big }}">{{ $v }}</div></div>
                @endforeach
            </div>
        </x-filament::section>
    @endif
</x-filament-panels::page>

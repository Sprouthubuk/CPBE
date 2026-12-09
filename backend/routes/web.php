<?php

use App\Models\AdminAction;
use App\Models\Competition;
use App\Models\Dispute;
use App\Models\IdCheck;
use App\Models\Order;
use App\Models\User;
use App\Services\Disputes;
use App\Services\Fulfilment;
use App\Services\Reports;
use App\Services\Segments;
use App\Support\Roles;
use App\Support\Spreadsheet;
use Barryvdh\DomPDF\Facade\Pdf;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Sprouthub\Verity\Models\Winner;

Route::get('/', function () {
    return view('welcome');
});

// A player's ID document, for admins only (the admin's ID Checks page links here). Never public.
Route::get('/admin/id-checks/{check}/{which}', function (IdCheck $check, string $which) {
    $user = request()->user();
    // An admin who has finished two-step sign-in (the admin makes every admin set it up before anything else),
    // in a role that checks ID (Roles 'verification'): marketing and finance never see ID documents.
    abort_unless($user && $user->canAccessPanel(Filament::getPanel('admin')) && $user->getAppAuthenticationSecret()
        && Roles::can($user, 'verification'), 403);
    abort_unless(in_array($which, ['photo', 'address'], true), 404);
    $path = $which === 'photo' ? $check->photo_path : $check->address_path;
    abort_unless(Storage::disk('local')->exists($path), 404);
    AdminAction::record($user, 'id_check.viewed', (string) $check->user_id, null, ['document' => $which]);

    return Storage::disk('local')->response($path, null, ['Cache-Control' => 'no-store, private', 'X-Robots-Tag' => 'noindex']);
})->name('admin.id-check-file');

// A dispute's printable evidence pack (SOW 2.15), for admins with the finance area only.
Route::get('/admin/evidence/{order}', function (string $order) {
    $user = request()->user();
    abort_unless($user && $user->canAccessPanel(Filament::getPanel('admin')) && $user->getAppAuthenticationSecret()
        && Roles::can($user, 'finance'), 403);
    $o = Order::query()->where('number', $order)->firstOrFail();
    AdminAction::record($user, 'dispute.evidence_viewed', $o->number, null);

    return response()->view('admin.evidence', ['order' => $o, 'e' => app(Disputes::class)->evidence($o),
        'disputes' => Dispute::query()->where('order_id', $o->id)->get()], 200, ['Cache-Control' => 'no-store, private', 'X-Robots-Tag' => 'noindex']);
})->name('admin.evidence');

// Report exports (SOW 2.14): Excel / CSV downloads and a printable page (save as PDF), reports area only.
Route::middleware('web')->group(function () {
    $allowed = function () {
        $user = request()->user();
        abort_unless($user && $user->canAccessPanel(Filament::getPanel('admin')) && $user->getAppAuthenticationSecret()
            && Roles::can($user, 'reports'), 403);

        return $user;
    };
    Route::get('/admin/reports/export/{what}.{format}', function (string $what, string $format) use ($allowed) {
        $user = $allowed();
        abort_unless(in_array($format, ['csv', 'xlsx', 'pdf'], true), 404);
        $r = app(Reports::class);
        $period = array_key_exists((string) request('period'), Reports::PERIODS) ? request('period') : 'month';
        [$from, $to] = $r->range($period);
        $rows = match ($what) {
            // SOW 2.16: figures only (no players area) means no emails here.
            'orders' => $r->orderRows($from, $to, Roles::can($user, 'players')),
            'competitions' => [['Competition', 'Type', 'Status', 'Sold', 'Max', 'Sold %', 'Revenue £', 'Tickets/hour', 'Forecast sold', 'Forecast revenue £', 'Prize cost £', 'Donation so far £', 'Donation forecast £', 'Break-even tickets', 'Profit so far £', 'Forecast profit £'],
                ...$r->competitions()->map(fn ($c) => [$c['title'], $c['type'], $c['status'], $c['sold'], $c['max'], $c['soldPct'], $c['revenue'] / 100, $c['perHour'],
                    $c['forecastSold'], $c['forecastRevenue'] / 100, $c['prizeCost'] / 100, $c['donation'] / 100, $c['forecastDonation'] / 100, $c['breakEvenTickets'], $c['profitSoFar'] / 100, $c['forecastProfit'] / 100])->all()],
            // Segments (emails and phones for the email and SMS platforms): the players or marketing area only.
            'segments' => Roles::can($user, 'players') || Roles::can($user, 'marketing') ? app(Segments::class)->rows((string) request('segment', 'all')) : abort(403),
            // Amendment 2: daily totals for the accounts, as columns or as journal lines.
            'daily' => ($rows = $r->dailyTotals($from, $to)) ? [array_keys($rows[0]), ...array_map(fn ($row) => array_map(fn ($v) => is_int($v) ? $v / 100 : $v, array_values($row)), $rows)] : [['Date']],
            'journal' => $r->journal($from, $to),
            // SOW 2.14 (after): each finished competition against its plan and earlier ones.
            'finished' => [['Competition', 'Type', 'Closed', 'Sold', 'Max', 'Sold %', 'Revenue £', 'Prizes £', 'Fees £', 'Other costs £', 'Donation £', 'Gross profit £', 'Profit £', 'Margin %', 'Against plan £', 'Margin vs earlier (pts)'],
                ...$r->finished($from, $to)->map(fn ($c) => [$c['title'], $c['type'], $c['closedAt']->timezone('Europe/London')->format('Y-m-d'), $c['sold'], $c['max'], $c['soldPct'],
                    $c['revenue'] / 100, $c['prizes'] / 100, $c['fees'] / 100, $c['otherCosts'] / 100, $c['donation'] / 100, $c['grossProfit'] / 100, $c['profit'] / 100, $c['marginPct'],
                    $c['vsPlan'] !== null ? $c['vsPlan'] / 100 : null, $c['vsEarlierPts']])->all()],
            default => abort(404),
        };
        AdminAction::record($user, 'report.exported', $what, null, ['format' => $format, 'period' => $period]);

        $name = "{$what}-{$period}-".now('Europe/London')->format('Y-m-d');
        if ($format === 'pdf') {
            return Pdf::loadView('admin.report-table-pdf', ['rows' => $rows, 'title' => ucfirst($what).' Report',
                'period' => Reports::PERIODS[$period]])->setPaper('a4', 'landscape')->download($name.'.pdf');
        }

        return Spreadsheet::download($rows, $name, $format);
    })->name('admin.reports.export');
    Route::get('/admin/reports/print', function () use ($allowed) {
        $allowed();
        $r = app(Reports::class);
        $period = array_key_exists((string) request('period'), Reports::PERIODS) ? request('period') : 'month';
        [$from, $to, $pf, $pt] = $r->range($period);

        $data = ['period' => $period, 'company' => $r->company($from, $to), 'customers' => $r->customers($from, $to, $pf, $pt),
            'competitions' => $r->competitions(), 'marketing' => $r->marketing($from, $to), 'headline' => $r->headline(), 'trend' => $r->trend('day')];
        // SOW 2.14: the summary as a real PDF download (?pdf=1), or the printable page.
        if (request()->boolean('pdf')) {
            return Pdf::loadView('admin.report-print', $data + ['pdf' => true])->setPaper('a4')
                ->download('business-report-'.$period.'-'.now('Europe/London')->format('Y-m-d').'.pdf');
        }

        return response()->view('admin.report-print', $data, 200, ['Cache-Control' => 'no-store, private']);
    })->name('admin.reports.print');
});

// The live draw reveal (SOW 2.4): a full-screen page to show on the stream once Verity has drawn.
Route::middleware('web')->get('/admin/live-draw/{competition}/reveal', function (Competition $competition) {
    $user = request()->user();
    abort_unless($user && $user->canAccessPanel(Filament::getPanel('admin')) && $user->getAppAuthenticationSecret()
        && Roles::can($user, 'competitions'), 403);
    abort_unless($competition->verity_ref !== null, 404);
    $v = Sprouthub\Verity\Models\Competition::query()->where('ref', $competition->verity_ref)->firstOrFail();
    $winners = Winner::query()->where('competition_id', $v->id)->where('type', 'main')->where('status', 'active')
        ->with('entry')->orderBy('id')->get()->map(function ($w) {
            $id = Fulfilment::userIdFromOwner((string) $w->owner_ref);
            $u = $id ? User::query()->whereNull('closed_at')->find($id) : null;

            return ['name' => $u?->publicName() ?? 'Postal entrant', 'prize' => $w->prize_name, 'ticket' => $w->entry ? (int) $w->entry->number : null];
        });

    return response()->view('admin.live-draw', ['c' => $competition, 'winners' => $winners, 'ref' => $v->ref], 200,
        ['Cache-Control' => 'no-store, private', 'X-Robots-Tag' => 'noindex']);
})->name('admin.live-draw.reveal');

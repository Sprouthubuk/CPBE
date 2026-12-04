<?php

namespace App\Console\Commands;

use App\Models\CostEntry;
use App\Models\User;
use App\Services\Conversion;
use App\Services\MarketingSync;
use App\Services\Segments;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

/**
 * SOW 2.18 / 3.3. --recover (every 15 minutes): abandoned checkout reminders. --segments (nightly): segment
 * tags to the email platform. --ad-spend (nightly): yesterday's Meta ad spend into Costs, when configured.
 */
class ConversionTasks extends Command
{
    protected $signature = 'platform:conversion {--recover} {--segments} {--ad-spend}';

    protected $description = 'Checkout reminders, marketing segment sync and ad spend import';

    public function handle(Conversion $conversion, MarketingSync $sync, Segments $segments): int
    {
        if ($this->option('recover')) {
            $this->info('reminders '.$conversion->recoverAbandoned());
        }
        if ($this->option('segments') && $sync->enabled()) {
            $tags = [];
            foreach (array_keys(Segments::SEGMENTS) as $s) {
                $segments->query($s)->pluck('id')->each(function ($id) use (&$tags, $s) {
                    $tags[$id][] = $s;
                });
            }
            foreach (User::query()->whereIn('id', array_keys($tags))->get() as $u) {
                $sync->contact($u, $tags[$u->id]);
            }
            $this->info('segments synced for '.count($tags).' players');
        }
        if ($this->option('ad-spend')) {
            $this->info('ad spend days: Meta '.$this->metaSpend().', Google '.$this->googleSpend());
        }

        return self::SUCCESS;
    }

    /** Meta Marketing API insights: spend per day for the last 7 days, upserted as actual marketing costs. */
    private function metaSpend(): int
    {
        $account = (string) config('services.meta.ad_account_id');
        $token = (string) config('services.meta.marketing_token');
        if ($account === '' || $token === '') {
            return 0;
        }
        $res = Http::timeout(20)->get('https://graph.facebook.com/'.config('services.meta.graph_version').'/act_'.preg_replace('/\D/', '', $account).'/insights', [
            'fields' => 'spend', 'time_increment' => 1, 'access_token' => $token,
            'time_range' => json_encode(['since' => now('Europe/London')->subDays(7)->toDateString(), 'until' => now('Europe/London')->toDateString()]),
        ]);
        if (! $res->successful()) {
            $this->warn('Meta did not return ad spend.');

            return 0;
        }
        $n = 0;
        foreach ((array) $res->json('data') as $row) {
            if (! isset($row['date_start'], $row['spend'])) {
                continue;
            }
            self::putSpend('meta', 'Meta Ads (imported)', $row['date_start'], (int) round(((float) $row['spend']) * 100));
            $n++;
        }

        return $n;
    }

    /** One imported row per channel and day, replaced as the platform updates it (today's figure grows during the day). */
    private static function putSpend(string $channel, string $note, string $date, int $pence): void
    {
        $existing = CostEntry::query()->whereDate('date', $date)->where(['category' => 'marketing', 'channel' => $channel, 'note' => $note])->first();
        $existing ? $existing->forceFill(['amount_pence' => $pence])->save()
            : CostEntry::query()->create(['date' => $date, 'category' => 'marketing', 'channel' => $channel, 'note' => $note, 'amount_pence' => $pence, 'basis' => 'actual']);
    }

    /**
     * Google Ads API (read only): cost per day for the last 7 days and today, as actual marketing costs. Needs the
     * account's customer id, a developer token and an OAuth refresh token for a user with access (all in .env).
     */
    private function googleSpend(): int
    {
        $g = config('services.google_ads');
        foreach (['customer_id', 'developer_token', 'client_id', 'client_secret', 'refresh_token'] as $k) {
            if ((string) ($g[$k] ?? '') === '') {
                return 0;
            }
        }
        $tok = Http::asForm()->timeout(20)->post('https://oauth2.googleapis.com/token', [
            'grant_type' => 'refresh_token', 'client_id' => $g['client_id'], 'client_secret' => $g['client_secret'], 'refresh_token' => $g['refresh_token'],
        ]);
        if (! $tok->successful() || ! $tok->json('access_token')) {
            $this->warn('Google did not give an access token.');

            return 0;
        }
        $customer = preg_replace('/\D/', '', (string) $g['customer_id']);
        $headers = ['developer-token' => $g['developer_token']];
        if ((string) ($g['login_customer_id'] ?? '') !== '') {
            $headers['login-customer-id'] = preg_replace('/\D/', '', (string) $g['login_customer_id']);
        }
        $from = now('Europe/London')->subDays(7)->toDateString();
        $to = now('Europe/London')->toDateString();
        $res = Http::withToken($tok->json('access_token'))->withHeaders($headers)->timeout(30)
            ->post("https://googleads.googleapis.com/{$g['api_version']}/customers/{$customer}/googleAds:search", [
                'query' => "SELECT segments.date, metrics.cost_micros FROM customer WHERE segments.date BETWEEN '{$from}' AND '{$to}'",
            ]);
        if (! $res->successful()) {
            $this->warn('Google Ads did not return spend.');

            return 0;
        }
        $n = 0;
        foreach ((array) $res->json('results') as $row) {
            $date = $row['segments']['date'] ?? null;
            if (! $date || ! isset($row['metrics']['costMicros'])) {
                continue;
            }
            self::putSpend('google', 'Google Ads (imported)', $date, (int) round(((int) $row['metrics']['costMicros']) / 10000));
            $n++;
        }

        return $n;
    }
}

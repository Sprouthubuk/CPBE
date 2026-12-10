<?php

namespace Tests\Feature;

use App\Models\PostalEntry;
use App\Models\PostalImportFormat;
use App\Models\PostalReference;
use App\Services\CompetitionState;
use App\Services\Postal;
use Tests\TestCase;

/** Amendment 7: postal entries matched automatically by the reference the entrant writes on them. */
class PostalReferencesTest extends TestCase
{
    private function provider(array $entries, string $token = 'provider-secret-token-123')
    {
        return $this->withToken($token)->postJson('/api/webhooks/postal', ['entries' => $entries]);
    }

    public function test_a_player_gets_one_reference_per_competition(): void
    {
        $c = $this->competition('draw');
        $other = $this->competition('draw');
        $u = $this->player();
        $a = $this->actingAs($u)->postJson('/api/me/postal-references', ['competitionId' => $c->id])->assertOk()->json('reference');
        $this->assertMatchesRegularExpression('/^PE[2-9A-HJKMNP-Z]{2} [2-9A-HJKMNP-Z]{4} [2-9A-HJKMNP-Z]{2}$/', $a);
        $this->assertSame($a, $this->postJson('/api/me/postal-references', ['competitionId' => $c->id])->json('reference'));
        $this->assertNotSame($a, $this->postJson('/api/me/postal-references', ['competitionId' => $other->id])->json('reference'));
        $this->postJson('/api/me/postal-references', ['competitionId' => $this->competition('draw', [], [], false)->id])->assertNotFound();
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/me/postal-references', ['competitionId' => $c->id])->assertUnauthorized();
    }

    public function test_the_provider_submits_references_and_entries_are_matched_once(): void
    {
        config(['services.postal.provider_token' => 'provider-secret-token-123']);
        $c = $this->competition('draw');
        $u = $this->player();
        $code = PostalReference::for($u, $c)->code;
        $at = now()->subHour()->toIso8601ZuluString();

        $this->provider([['id' => 'env-1', 'reference' => strtolower(PostalReference::pretty($code)), 'receivedAt' => $at]], 'wrong')->assertUnauthorized();
        $res = $this->provider([
            ['id' => 'env-1', 'reference' => strtolower(PostalReference::pretty($code)), 'receivedAt' => $at],
            ['id' => 'env-2', 'reference' => 'PEZZZZZZZZ', 'receivedAt' => $at],
        ])->assertOk()->json('results');
        $this->assertSame(['entered', 'unmatched'], array_column($res, 'status'));
        $again = $this->provider([['id' => 'env-1', 'reference' => $code, 'receivedAt' => $at]])->json('results.0');
        $this->assertSame(['entered', true], [$again['status'], $again['duplicate']]);
        $p = PostalEntry::query()->sole();
        $this->assertSame([$u->id, 'provider', $code, null], [$p->user_id, $p->source, $p->reference, $p->logged_by]);
        $this->assertSame(1, app(CompetitionState::class)->held($c->refresh(), $u->ownerRef()));
    }

    public function test_the_same_checks_apply_as_a_hand_logged_envelope(): void
    {
        config(['services.postal.provider_token' => 'provider-secret-token-123']);
        $c = $this->competition('draw', ['closes_at' => now()->addHour()]);
        $u = $this->player();
        $code = PostalReference::for($u, $c)->code;
        $u->forceFill(['self_excluded_until' => now()->addMonths(6)])->save();
        $this->assertSame('refused', $this->provider([['id' => 'x1', 'reference' => $code, 'receivedAt' => now()->subMinute()->toIso8601ZuluString()]])->json('results.0.status'));
        $u->forceFill(['self_excluded_until' => null])->save();
        $this->assertSame('refused', $this->provider([['id' => 'x2', 'reference' => $code, 'receivedAt' => now()->addHours(2)->toIso8601ZuluString()]])->json('results.0.status'));
    }

    public function test_an_admin_csv_can_match_by_reference_without_choosing_the_competition(): void
    {
        $admin = $this->admin();
        $c = $this->competition('draw');
        $u = $this->player();
        $code = PostalReference::for($u, $c)->code;
        $r = app(Postal::class)->importCsv(null, "reference,received_at,id\n".PostalReference::pretty($code).','.now('Europe/London')->subHour()->format('d/m/Y H:i').",A1\nNOPE,".now('Europe/London')->format('d/m/Y').",A2\n", $admin);
        $this->assertSame([1, 1], [$r['entered'], $r['refused']]);
        $this->assertSame('csv', PostalEntry::query()->value('source'));

        $this->expectException(\InvalidArgumentException::class);
        app(Postal::class)->importCsv(null, "email,received_at\na@b.c,21/11/2026", $admin);
    }

    /** Deep scan: a provider's long envelope id (over the column's 100 characters) stopped the import part-way on MySQL. */
    public function test_a_long_envelope_id_still_imports_once(): void
    {
        $admin = $this->admin();
        $c = $this->competition('draw');
        $code = PostalReference::pretty(PostalReference::for($this->player(), $c)->code);
        $id = str_repeat('E', 150);
        $csv = "reference,received_at,id\n{$code},".now('Europe/London')->subHour()->format('d/m/Y H:i').",{$id}\n";
        $this->assertSame(1, app(Postal::class)->importCsv(null, $csv, $admin)['entered']);
        $again = app(Postal::class)->importCsv(null, $csv, $admin);
        $this->assertSame([0, 'duplicate'], [$again['entered'], $again['rows'][0]['status']]);
        $this->assertLessThanOrEqual(100, strlen((string) PostalEntry::query()->value('provider_ref')));
    }

    public function test_any_providers_file_layout_imports_once_its_format_is_saved(): void
    {
        $admin = $this->admin();
        $c = $this->competition('draw');
        $other = $this->competition('draw');
        $u = $this->player(['email' => 'post@example.com']);
        $code = PostalReference::pretty(PostalReference::for($u, $c)->code);
        $f = PostalImportFormat::query()->create(['name' => 'Acme Mailroom', 'delimiter' => ';', 'reference_column' => 'Entry Ref',
            'email_column' => 'E-mail', 'received_column' => 'Date In', 'received_time_column' => 'Time In', 'id_column' => 'Item No', 'date_format' => 'd.m.Y']);
        $this->assertSame(['entry_ref', 'e_mail', 'date_in', 'time_in', 'item_no'], [$f->reference_column, $f->email_column, $f->received_column, $f->received_time_column, $f->id_column]);
        $day = now('Europe/London')->subDay();
        $csv = "Item No;Entry Ref;E-mail;Date In;Time In\n"
            ."77;{$code};;{$day->format('d.m.Y')};09:15\n"
            ."78;;post@example.com;{$day->format('d.m.Y')};09:16\n"
            ."77;{$code};;{$day->format('d.m.Y')};09:15\n";
        $r = app(Postal::class)->importCsv($other, $csv, $admin, $f);
        $this->assertSame(2, $r['entered'], json_encode($r['rows']));
        $byRef = PostalEntry::query()->where('source', 'csv')->whereNotNull('reference')->sole();
        $this->assertSame([$c->id, '09:15'], [$byRef->competition_id, $byRef->received_at->timezone('Europe/London')->format('H:i')]);
        $this->assertSame(1, PostalEntry::query()->where('competition_id', $other->id)->where('status', 'entered')->count(), 'the email row goes to the chosen competition');
        $this->assertSame('duplicate', $r['rows'][2]['status'], 'the repeated envelope is not entered twice');

        $this->expectException(\InvalidArgumentException::class);
        app(Postal::class)->importCsv(null, "Ref;When\nX;01.01.2026\n", $admin, $f);
    }

    public function test_a_format_needs_a_reference_or_email_column(): void
    {
        $this->expectException(\DomainException::class);
        PostalImportFormat::query()->create(['name' => 'Bad', 'delimiter' => ',', 'received_column' => 'date']);
    }

    public function test_the_provider_route_is_off_until_a_token_is_set(): void
    {
        config(['services.postal.provider_token' => null]);
        $this->provider([['id' => 'a', 'reference' => 'PE', 'receivedAt' => now()->toIso8601ZuluString()]], '')->assertNotFound();
    }
}

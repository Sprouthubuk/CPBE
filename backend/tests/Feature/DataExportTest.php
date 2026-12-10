<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\Setting;
use App\Models\WebhookEndpoint;
use App\Services\DataExport;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Amendment 27: a full monthly copy of the database, to storage the Client controls. */
class DataExportTest extends TestCase
{
    private function open(string $path, ?string $password = null): \ZipArchive
    {
        $tmp = tempnam(sys_get_temp_dir(), 'zt');
        file_put_contents($tmp, Storage::disk('client_export')->get($path));
        $z = new \ZipArchive;
        $this->assertTrue($z->open($tmp));
        if ($password) {
            $z->setPassword($password);
        }

        return $z;
    }

    public function test_every_table_is_exported_without_sign_in_secrets(): void
    {
        Storage::fake('client_export');
        $c = $this->competition('draw');
        $u = $this->player();
        ApiToken::issue('Xero', $this->admin());
        WebhookEndpoint::query()->create(['name' => 'CRM', 'url' => 'https://crm.example.com/h', 'events' => ['order.paid']]);

        $this->artisan('platform:export-data')->assertSuccessful();
        $files = Storage::disk('client_export')->files('exports');
        $this->assertCount(1, $files);
        $z = $this->open($files[0]);

        $manifest = json_decode($z->getFromName('manifest.json'), true);
        $this->assertArrayHasKey('verity_competitions', $manifest['tables'], "Verity's records go too");
        $this->assertArrayNotHasKey('sessions', $manifest['tables']);
        $users = array_map(fn ($l) => json_decode($l, true), array_filter(explode("\n", $z->getFromName('users.jsonl'))));
        $this->assertContains($u->email, array_column($users, 'email'));
        $this->assertArrayNotHasKey('password', $users[0]);
        $this->assertArrayNotHasKey('app_authentication_secret', $users[0]);
        $this->assertStringNotContainsString('token_hash', $z->getFromName('api_tokens.jsonl'));
        $this->assertStringNotContainsString('"secret"', $z->getFromName('webhook_endpoints.jsonl'));
        $this->assertSame(1, $manifest['tables']['competitions']['rows']);
        $this->assertStringContainsString($c->slug, $z->getFromName('competitions.jsonl'));
        $this->assertStringContainsString('exports/', (string) Setting::get('data_export_last'));
    }

    /**
     * On a Forge server one database user sees every site's database, and Laravel's table list covers them all: the
     * export listed other databases' tables and failed (or doubled tables). Only this site's database is exported.
     */
    public function test_only_this_sites_database_is_exported(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            // MySQL: the list is this database's own tables, once each (whatever else the user can see).
            $own = array_map(fn ($r) => array_values((array) $r)[0], DB::select('SHOW TABLES'));
            $tables = app(DataExport::class)->tables();
            $this->assertSame($tables, array_values(array_unique($tables)));
            $this->assertEmpty(array_diff($tables, $own));

            return;
        }
        DB::statement("ATTACH DATABASE ':memory:' AS other_site");
        DB::statement('CREATE TABLE other_site.their_orders (id INTEGER PRIMARY KEY)');
        $tables = app(DataExport::class)->tables();
        $this->assertNotContains('their_orders', $tables);
        $this->assertSame($tables, array_values(array_unique($tables)));
        $this->assertContains('users', $tables);
    }

    public function test_a_password_encrypts_the_export_and_a_storage_failure_is_reported(): void
    {
        Storage::fake('client_export');
        config(['services.data_export.password' => 'client-chosen-password']);
        $this->competition('draw');
        [$path] = app(DataExport::class)->run('client_export');
        $z = $this->open($path);
        $this->assertFalse(@$z->getFromName('manifest.json'), 'unreadable without the password');
        $this->assertNotFalse($this->open($path, 'client-chosen-password')->getFromName('manifest.json'));

        config(['services.data_export.disk' => 'missing_disk']);
        $this->artisan('platform:export-data')->assertFailed();
    }

    public function test_it_runs_on_the_first_of_each_month(): void
    {
        $events = collect(app(Schedule::class)->events())->filter(fn ($e) => str_contains((string) $e->command, 'platform:export-data'));
        $this->assertCount(1, $events);
        $this->assertSame('17 3 1 * *', $events->first()->expression);
    }
}

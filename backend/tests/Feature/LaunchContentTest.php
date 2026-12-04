<?php

namespace Tests\Feature;

use App\Models\Page;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/** What a real server gets from `db:seed` and `platform:legal-pages`. */
class LaunchContentTest extends TestCase
{
    public function test_legal_pages_load_from_the_old_site_wording_and_show_on_the_api(): void
    {
        Page::query()->delete(); // the migration has already loaded them once
        $this->artisan('platform:legal-pages')->assertSuccessful();

        foreach (['terms', 'free-entry', 'privacy', 'cookies', 'complaints', 'player-protection', 'website-terms'] as $slug) {
            $page = Page::query()->findOrFail($slug);
            $this->assertNotSame('sample', $page->version);
            $this->assertStringNotContainsString('placeholder', strtolower($page->html));
            $this->getJson("/api/pages/{$slug}")->assertOk()->assertJsonPath('title', $page->title);
        }
        $terms = Page::query()->findOrFail('terms')->html;
        $this->assertStringContainsString('DRAFT – Brand Name to confirm', $terms);
        $this->assertStringContainsString('<h2 id="1-who-we-are">1. Who We Are</h2>', $terms);
        // Version 2.0 (18 Nov 2026): none of the old template wording, nothing the site doesn't do. (£250 is back only as
        // the Voluntary Code's credit card limit, on the player protection page.)
        $all = strtolower(Page::query()->where('slug', '!=', 'player-protection')->pluck('html')->implode(' '));
        foreach (['grievance', 'every ticket wins', 'holiday in question', 'welcome bonus', '£250'] as $gone) {
            $this->assertStringNotContainsString($gone, $all);
        }
        $this->assertStringContainsString('ico.org.uk', Page::query()->findOrFail('privacy')->html);
        $this->assertSame('2.1', Page::query()->findOrFail('terms')->version);
        $this->assertStringContainsString('[Address TBC]', Page::query()->findOrFail('free-entry')->html);
        // SOW 2.17 / Terms 17.5: English is the official version; SOW 3.5: website terms of use and a responsible-play policy.
        $this->assertStringContainsString('English version of these terms', Page::query()->findOrFail('terms')->html);
        // Meta's prize promotion review expects the terms to say the platform doesn't sponsor or run it.
        $this->assertStringContainsString('not sponsored, endorsed or run by', Page::query()->findOrFail('terms')->html);
        $this->assertSame('Responsible Play Policy', Page::query()->findOrFail('player-protection')->title);
        $this->assertStringContainsString('official version', Page::query()->findOrFail('website-terms')->html);
    }

    public function test_wording_edited_in_the_admin_is_kept_unless_forced(): void
    {
        Page::query()->delete();
        Page::query()->create(['slug' => 'terms', 'title' => 'Terms & Conditions', 'version' => '2.0', 'html' => '<p>Edited by the owner</p>']);
        Page::query()->create(['slug' => 'privacy', 'title' => 'Privacy Policy', 'version' => 'sample', 'html' => '<p>Sample</p>']);

        $this->artisan('platform:legal-pages')->assertSuccessful();

        $this->assertSame('<p>Edited by the owner</p>', Page::query()->findOrFail('terms')->html);
        $this->assertStringNotContainsString('Sample', Page::query()->findOrFail('privacy')->html);

        $this->artisan('platform:legal-pages', ['--force' => true])->assertSuccessful();
        $this->assertStringContainsString('DRAFT – Brand Name to confirm', Page::query()->findOrFail('terms')->html);
    }

    public function test_db_seed_makes_no_accounts(): void
    {
        $this->seed();

        $this->assertSame(0, User::query()->count());
        $this->assertSame(7, Page::query()->count());
    }

    public function test_the_meta_pixel_id_reaches_the_site_only_when_it_is_a_real_id(): void
    {
        $this->getJson('/api/site')->assertOk()->assertJsonPath('metaPixelId', null);
        Setting::put('meta_pixel_id', '<script>');
        Cache::flush();
        $this->getJson('/api/site')->assertJsonPath('metaPixelId', null);
        Setting::put('meta_pixel_id', '123456789012345');
        Cache::flush();
        $this->getJson('/api/site')->assertJsonPath('metaPixelId', '123456789012345');
    }
}

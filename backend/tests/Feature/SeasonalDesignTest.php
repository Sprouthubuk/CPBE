<?php

namespace Tests\Feature;

use App\Filament\Pages\SiteSettings;
use App\Models\AdminAction;
use App\Models\Setting;
use Livewire\Livewire;
use Tests\TestCase;

/** SOW 2.1 (9 Dec 2026): a seasonal look set from the admin, switched on and off at any time. */
class SeasonalDesignTest extends TestCase
{
    public function test_off_by_default_and_each_look_has_its_own_colour_and_banner(): void
    {
        $this->getJson('/api/site')->assertOk()->assertJsonPath('season', null);

        Setting::put('season_theme', 'christmas');
        $this->getJson('/api/site')->assertJsonPath('season', ['theme' => 'christmas', 'colour' => '#D7322B',
            'bannerText' => 'Christmas Competitions Are Live', 'bannerLink' => null, 'image' => null]);

        Setting::put('season_theme', 'black_friday');
        Setting::put('season_banner_text', 'Black Friday: Bonus Tickets On Every Draw');
        Setting::put('season_banner_link', '/competitions');
        $this->getJson('/api/site')->assertJsonPath('season.colour', '#F5C542')
            ->assertJsonPath('season.bannerText', 'Black Friday: Bonus Tickets On Every Draw')->assertJsonPath('season.bannerLink', '/competitions');
    }

    public function test_only_safe_values_reach_the_site_and_it_switches_off_by_itself_at_the_end_date(): void
    {
        Setting::put('season_theme', 'custom');
        Setting::put('season_colour', 'red;}body{display:none');
        Setting::put('season_banner_link', 'https://evil.example');
        Setting::put('season_image', '../../.env');
        $s = $this->getJson('/api/site')->json('season');
        $this->assertSame(['#2FD36B', null, null], [$s['colour'], $s['bannerLink'], $s['image']]);

        Setting::put('season_image', 'seasonal/snow.webp');
        Setting::put('season_ends_at', now()->addHour()->toDateTimeString());
        $this->assertSame('/storage/seasonal/snow.webp', $this->getJson('/api/site')->json('season.image'));
        $this->travel(2)->hours();
        $this->getJson('/api/site')->assertJsonPath('season', null);
    }

    public function test_an_admin_switches_it_on_and_off_and_it_is_logged(): void
    {
        $this->actingAs($this->admin());
        Livewire::test(SiteSettings::class)->fillForm(['season_theme' => 'christmas'])->call('save')->assertHasNoFormErrors();
        $this->assertSame('christmas', $this->getJson('/api/site')->json('season.theme'));
        Livewire::test(SiteSettings::class)->fillForm(['season_theme' => ''])->call('save')->assertHasNoFormErrors();
        $this->getJson('/api/site')->assertJsonPath('season', null);
        $this->assertSame(2, AdminAction::query()->where('action', 'settings.saved')->count());
    }
}

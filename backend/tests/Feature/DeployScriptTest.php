<?php

namespace Tests\Feature;

use App\Models\Page;
use Tests\TestCase;

/**
 * Overnight review: the legal pages are meant to load on deploy (CLAUDE.md), but only the seeder ran the command, so a
 * new live server would have had no Terms, Privacy or Complaints pages. The deploy script now runs it after migrating,
 * and it never overwrites wording edited in the admin.
 */
class DeployScriptTest extends TestCase
{
    public function test_the_deploy_loads_the_legal_pages_after_migrating_and_keeps_edits(): void
    {
        $script = (string) file_get_contents(base_path('../deploy/forge-deploy.sh'));
        $migrate = strpos($script, 'artisan migrate --force');
        $legal = strpos($script, 'artisan platform:legal-pages');
        $this->assertNotFalse($legal);
        $this->assertGreaterThan($migrate, $legal);
        $this->assertStringNotContainsString('platform:legal-pages --force', $script);

        $this->artisan('platform:legal-pages')->assertSuccessful();
        $page = Page::query()->where('slug', 'complaints')->firstOrFail();
        $page->forceFill(['html' => '<p>Our own wording.</p>'])->save();
        $this->artisan('platform:legal-pages')->assertSuccessful();
        $this->assertSame('<p>Our own wording.</p>', $page->refresh()->html);
    }
}

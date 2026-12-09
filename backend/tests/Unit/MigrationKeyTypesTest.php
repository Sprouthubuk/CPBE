<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Some tables are keyed by ULIDs (strings), most by numbers. A column pointing at a ULID table must be a ULID too:
 * SQLite (the test database) accepts either, but MySQL (CI and the live server) refuses the migration, so a
 * mismatch only shows up on deploy. This reads every migration and fails on any such mismatch.
 */
class MigrationKeyTypesTest extends TestCase
{
    public function test_columns_pointing_at_ulid_tables_are_ulids(): void
    {
        $files = glob(__DIR__.'/../../database/migrations/*.php');
        $all = implode("\n", array_map('file_get_contents', $files));

        preg_match_all("/Schema::create\('([a-z_]+)',[^\n]*\n\s*\\\$t->(?:ulid|uuid)\('id'\)/", $all, $m);
        $ulidTables = $m[1];
        $this->assertContains('competitions', $ulidTables, 'the check should find the ULID tables');

        $wrong = [];
        foreach ($files as $file) {
            foreach (file($file) as $n => $line) {
                if (! preg_match("/foreignId\('([a-z_]+)'\)(.*)/", $line, $f)) {
                    continue;
                }
                $target = preg_match("/constrained\('([a-z_]+)'/", $f[2], $c) ? $c[1]
                    : (str_contains($f[2], 'constrained(') ? preg_replace('/_id$/', '', $f[1]).'s' : null);
                if ($target !== null && in_array($target, $ulidTables, true)) {
                    $wrong[] = basename($file).':'.($n + 1)." {$f[1]} → {$target} (use foreignUlid)";
                }
            }
        }
        $this->assertSame([], $wrong);
    }
}

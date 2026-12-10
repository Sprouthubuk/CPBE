<?php

namespace Tests\Unit;

use App\Support\Spreadsheet;
use Tests\TestCase;

/**
 * Deep scan: exports hold text players typed (names, messages). In an Excel file, OpenSpout makes any text starting
 * with "=" a live formula, so a name like =HYPERLINK(...) ran in the admin's spreadsheet. Text is always text now,
 * in both formats.
 */
class SpreadsheetTest extends TestCase
{
    private function body(string $format): string
    {
        $res = Spreadsheet::download([['Name', 'Spent'], ['=HYPERLINK("https://evil.example","Click")', 500], ["\t=1+1", 1]], 'players', $format);
        ob_start();
        $res->sendContent();

        return (string) ob_get_clean();
    }

    public function test_an_excel_export_never_holds_a_formula(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'x');
        file_put_contents($file, $this->body('xlsx'));
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($file) === true);
        $sheet = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        unlink($file);
        $this->assertStringNotContainsString('<f>', $sheet);
        $this->assertStringContainsString('HYPERLINK', $sheet, 'the text is still there, as text');
    }

    public function test_a_csv_export_neutralises_formula_starts_including_a_leading_tab(): void
    {
        $csv = $this->body('csv');
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringContainsString("'\t=1+1", $csv);
    }
}

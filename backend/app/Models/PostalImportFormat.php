<?php

namespace App\Models;

use App\Services\Postal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * SOW 2.7: how one postal entry provider lays out its file: which column holds the reference (or email), when the
 * envelope arrived (one column, or a date and a time column), the provider's own id, the separator and, if its dates
 * aren't in a usual UK form, their format (PHP date format, e.g. "d.m.Y H:i").
 */
class PostalImportFormat extends Model
{
    public const DELIMITERS = [',' => 'Comma', ';' => 'Semicolon', "\t" => 'Tab', '|' => 'Pipe'];

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::saving(function (self $f) {
            if (! array_key_exists($f->delimiter, self::DELIMITERS)) {
                throw new \DomainException('Choose comma, semicolon, tab or pipe.');
            }
            if (blank($f->reference_column) && blank($f->email_column)) {
                throw new \DomainException('Name the column with the reference, or the one with the email address.');
            }
            foreach (['reference_column', 'email_column', 'received_column', 'received_time_column', 'id_column'] as $k) {
                $f->{$k} = filled($f->{$k}) ? self::key((string) $f->{$k}) : null;
            }
        });
    }

    /** Headings are matched the way the CSV reader keys them: lower case, spaces and dashes as underscores. */
    public static function key(string $heading): string
    {
        return strtolower(str_replace([' ', '-'], '_', trim($heading)));
    }

    /**
     * One row of the provider's file in the platform's own column names.
     *
     * @param  array<string, string>  $r
     * @return array{reference?: string, email?: string, received_at: string, id?: string}
     */
    public function map(array $r): array
    {
        $at = trim($r[$this->received_column] ?? '');
        if ($this->received_time_column && trim($r[$this->received_time_column] ?? '') !== '') {
            $at .= ' '.trim($r[$this->received_time_column]);
        }
        $out = ['received_at' => $at];
        if ($this->reference_column && trim($r[$this->reference_column] ?? '') !== '') {
            $out['reference'] = trim($r[$this->reference_column]);
        } elseif ($this->email_column) {
            $out['email'] = trim($r[$this->email_column] ?? '');
        }
        if ($this->id_column && trim($r[$this->id_column] ?? '') !== '') {
            $out['id'] = trim($r[$this->id_column]);
        }

        return $out;
    }

    /** The arrival time in UK time, using this provider's date format when it has one. */
    public function time(string $s): ?Carbon
    {
        if ($this->date_format) {
            $fmt = $this->received_time_column && str_contains($s, ' ') && ! str_contains($this->date_format, 'H') ? $this->date_format.' H:i' : $this->date_format;
            $d = \DateTime::createFromFormat('!'.$fmt, trim($s), new \DateTimeZone('Europe/London'));
            $e = \DateTime::getLastErrors();
            if ($d && (! $e || ($e['warning_count'] === 0 && $e['error_count'] === 0))) {
                return Carbon::instance($d)->utc();
            }

            return null;
        }

        return Postal::ukTime($s);
    }
}

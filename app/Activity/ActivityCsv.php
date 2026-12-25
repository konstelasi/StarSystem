<?php

namespace App\Activity;

use App\Models\Activity;

/**
 * Log rows as CSV lines that a spreadsheet opens without running anything.
 *
 * Names and typed addresses come from people, some of them signed out, and
 * a spreadsheet runs a cell that starts like a formula.
 */
final class ActivityCsv
{
    private const HEADINGS = ['Time (UTC)', 'Person', 'Event', 'Subject', 'Details', 'Network address'];

    public static function headings(): string
    {
        // The mark at the start tells Excel the file is UTF-8.
        return "\u{FEFF}".self::line(self::HEADINGS);
    }

    public static function row(Activity $row): string
    {
        return self::line([
            $row->created_at->utc()->format('Y-m-d H:i:s'),
            (string) $row->actor_name,
            ActivityAction::label($row->action),
            (string) $row->subject_label,
            implode(', ', ActivityDescriber::details($row)),
            (string) $row->ip_address,
        ]);
    }

    /**
     * @param  list<string>  $cells
     */
    private static function line(array $cells): string
    {
        return implode(',', array_map(fn (string $cell) => '"'.str_replace('"', '""', self::plain($cell)).'"', $cells))."\r\n";
    }

    /**
     * The cell with an apostrophe before anything a spreadsheet would read
     * as the start of a formula.
     */
    private static function plain(string $cell): string
    {
        if (preg_match('/\A\s*[=+\-@]|\A[\t\r\n]/', $cell) === 1) {
            return "'".$cell;
        }

        // Spreadsheets in some languages split cells at a semicolon or a tab,
        // which would put what follows at the start of a new one.
        return (string) preg_replace('/([;\t\r\n]\s*)(?=[=+\-@])/', "$1'", $cell);
    }
}

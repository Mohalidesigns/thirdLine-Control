<?php

namespace App\Services;

use App\Models\RacmLine;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\RichText\RichText;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * CR-05 phase 2: the client's RACM workbook, read but not interpreted.
 *
 *  - Columns are found by header, so a moved column does not shift data.
 *  - A blank cell takes its neighbour's value only inside a real merge. This
 *    sheet's blanks mean "not answered"; carrying the last value down would
 *    answer for the client.
 *  - Filtered and hidden rows are read like any other.
 *  - Formulas are never evaluated: the value Excel last saved is used.
 */
class RacmWorkbookReader
{
    public const MASTER = 'Consolidated';

    public const OTHER = 'Consolidated - Sent';

    /** Auditor batches: compared with the master, kept as snapshots, never imported. */
    public const SNAPSHOT_PREFIX = 'sent to auditor';

    private const MAX_ROWS = 5000;

    /** field => header spellings, lowercased with punctuation removed. */
    private const HEADERS = [
        'fsli' => ['fsli'],
        'process_ref' => ['processnumber', 'processno', 'process'],
        'process_name' => ['processname'],
        'owner' => ['processcontrolowner', 'controlowner', 'processowner'],
        'risk_name' => ['riskname'],
        'risk_description' => ['riskdescription'],
        'objective' => ['controlobjective'],
        'completeness' => ['completeness'],
        'accuracy' => ['accuracy'],
        'classification' => ['classification'],
        'existence_occurrence' => ['existenceoccurrence', 'existenceandoccurrence', 'existenceoroccurrence'],
        'rights_obligations' => ['rightsandobligations', 'rightsobligations'],
        'valuation_allocation' => ['valuationorallocation', 'valuationallocation', 'valuationandallocation'],
        'presentation_disclosure' => ['presentationdisclosure', 'presentationanddisclosure'],
        'control_number' => ['control', 'controlno', 'controlnumber'],
        'description' => ['controldescription'],
        'frequency' => ['controlfrequency', 'frequency'],
        'significance' => ['controlsignificance', 'significance'],
        'type' => ['controltype', 'type'],
        'method' => ['controlmethod', 'method'],
        'applications' => ['itdependenciesnamesofapplication', 'itdependencies'],
        'fraud' => ['fraudcontrol'],
        'spreadsheet' => ['keyspreadsheet'],
        'design' => ['controldesigngap'],
        'operating' => ['controloperatingeffectiveness'],
    ];

    private const REQUIRED = [
        'fsli', 'process_ref', 'risk_name', 'control_number', 'description',
        'frequency', 'significance', 'type', 'method', 'operating',
    ];

    /** Fields whose line breaks are part of the text. */
    private const MULTILINE = ['risk_description', 'objective', 'description', 'owner', 'applications'];

    /**
     * @return array{company: ?string, sheets: array<int, array<string, mixed>>, master: array<int, array<string, mixed>>, other: array<int, array<string, mixed>>, snapshots: array<string, array<int, array<string, mixed>>>}
     */
    public function read(string $path): array
    {
        try {
            $reader = IOFactory::createReaderForFile($path);
            // Not read-data-only: that mode drops the merge ranges.
            $book = $reader->load($path);
        } catch (\Throwable) {
            throw ValidationException::withMessages([
                'file' => 'This file could not be read as an Excel workbook.',
            ]);
        }

        $result = ['company' => null, 'sheets' => [], 'master' => [], 'other' => [], 'snapshots' => []];
        $found = false;

        foreach ($book->getAllSheets() as $sheet) {
            $role = $this->role($sheet->getTitle());

            if ($role === null) {
                continue;
            }

            $header = $this->header($sheet);

            if ($header === null) {
                if ($role !== 'snapshot') {
                    throw ValidationException::withMessages([
                        'file' => sprintf('"%s" has no header row naming "Process Number" and "Control #".', $sheet->getTitle()),
                    ]);
                }

                continue;
            }

            [$headerRow, $columns] = $header;

            if ($role === 'master') {
                $missing = array_diff(self::REQUIRED, array_keys($columns));

                if ($missing !== []) {
                    throw ValidationException::withMessages([
                        'file' => sprintf('"%s" is missing these columns: %s.', $sheet->getTitle(), implode(', ', $missing)),
                    ]);
                }

                $found = true;
                $result['company'] = $this->company($sheet, $headerRow);
            }

            $rows = $this->rows($sheet, $headerRow, $columns);

            $result['sheets'][] = [
                'name' => $sheet->getTitle(),
                'role' => $role,
                'hidden' => $sheet->getSheetState() !== Worksheet::SHEETSTATE_VISIBLE,
                'rows' => count($rows),
                'comments' => count($sheet->getComments()),
            ];

            if ($role === 'snapshot') {
                $result['snapshots'][$sheet->getTitle()] = $rows;
            } else {
                $result[$role] = $rows;
            }
        }

        $book->disconnectWorksheets();

        if (! $found) {
            throw ValidationException::withMessages([
                'file' => sprintf('This workbook has no "%s" sheet, which holds the matrix.', self::MASTER),
            ]);
        }

        return $result;
    }

    private function role(string $title): ?string
    {
        $name = self::fold($title);

        return match (true) {
            $name === self::fold(self::MASTER) => 'master',
            $name === self::fold(self::OTHER) => 'other',
            str_starts_with($name, self::SNAPSHOT_PREFIX) => 'snapshot',
            default => null,
        };
    }

    /** @return array{0: int, 1: array<string, int>}|null header row and field => column index */
    private function header(Worksheet $sheet): ?array
    {
        $lookup = [];

        foreach (self::HEADERS as $field => $spellings) {
            foreach ($spellings as $spelling) {
                $lookup[$spelling] = $field;
            }
        }

        $last = min(80, Coordinate::columnIndexFromString($sheet->getHighestDataColumn()));

        for ($row = 1; $row <= 20; $row++) {
            $columns = [];

            for ($column = 1; $column <= $last; $column++) {
                $key = preg_replace('/[^a-z0-9]/', '', self::fold($this->cellText($sheet, $column, $row)));
                $field = $lookup[$key] ?? null;

                if ($field !== null && ! isset($columns[$field])) {
                    $columns[$field] = $column;
                }
            }

            if (isset($columns['process_ref'], $columns['control_number'])) {
                return [$row, $columns];
            }
        }

        return null;
    }

    private function company(Worksheet $sheet, int $headerRow): ?string
    {
        for ($row = 1; $row < $headerRow; $row++) {
            if (! str_starts_with(self::fold($this->cellText($sheet, 1, $row)), 'company')) {
                continue;
            }

            for ($column = 2; $column <= 10; $column++) {
                $value = self::line($this->cellText($sheet, $column, $row));

                if ($value !== '') {
                    return mb_substr($value, 0, 255);
                }
            }
        }

        return null;
    }

    /**
     * @param  array<string, int>  $columns
     * @return array<int, array{sheet: string, row_no: int, process_ref: string, process_key: string, fields: array<string, string>, comments: array<int, array{cell: string, text: string}>}>
     */
    private function rows(Worksheet $sheet, int $headerRow, array $columns): array
    {
        $highest = $sheet->getHighestDataRow();

        if ($highest - $headerRow > self::MAX_ROWS) {
            throw ValidationException::withMessages([
                'file' => sprintf('"%s" has more than %d rows, which is not a matrix.', $sheet->getTitle(), self::MAX_ROWS),
            ]);
        }

        $merged = $this->mergeAnchors($sheet, $headerRow, $highest, $columns);
        $comments = $this->comments($sheet);
        $rows = [];

        for ($row = $headerRow + 1; $row <= $highest; $row++) {
            $fields = [];

            foreach ($columns as $field => $column) {
                [$c, $r] = $merged["{$column}:{$row}"] ?? [$column, $row];
                $text = $this->cellText($sheet, $c, $r);
                $fields[$field] = in_array($field, self::MULTILINE, true) ? self::block($text) : self::line($text);
            }

            // A row nobody wrote anything on. Merged leftovers alone are not a row.
            $own = array_filter($columns, fn (int $column) => self::line($this->cellText($sheet, $column, $row)) !== '');

            if ($own === []) {
                continue;
            }

            $rows[] = [
                'sheet' => $sheet->getTitle(),
                'row_no' => $row,
                'process_ref' => $fields['process_ref'],
                'process_key' => self::key($fields['process_ref']),
                'fields' => $fields,
                'comments' => $comments[$row] ?? [],
            ];
        }

        return $rows;
    }

    /** @return array<string, array{0: int, 1: int}> "col:row" => its merge's top-left cell */
    private function mergeAnchors(Worksheet $sheet, int $headerRow, int $highest, array $columns): array
    {
        $anchors = [];

        foreach ($sheet->getMergeCells() as $range) {
            [[$c1, $r1], [$c2, $r2]] = Coordinate::rangeBoundaries($range);
            [$c1, $r1, $c2, $r2] = [(int) $c1, (int) $r1, (int) $c2, (int) $r2];

            // Only within one column: a cell merged across columns is a
            // heading, and its text belongs to neither field.
            if ($r1 <= $headerRow || $c1 !== $c2 || ! in_array($c1, $columns, true)) {
                continue;
            }

            for ($row = $r1 + 1; $row <= min($r2, $highest); $row++) {
                $anchors["{$c1}:{$row}"] = [$c1, $r1];
            }
        }

        return $anchors;
    }

    /** @return array<int, array<int, array{cell: string, text: string}>> by row */
    private function comments(Worksheet $sheet): array
    {
        $byRow = [];

        foreach ($sheet->getComments() as $cell => $comment) {
            $text = self::block($comment->getText()->getPlainText());
            // Excel's own preamble on a threaded comment.
            $text = trim(preg_replace('/^\[Threaded comment\].*?Comment:\s*/su', '', $text));

            if ($text !== '') {
                [, $row] = Coordinate::coordinateFromString($cell);
                $byRow[(int) $row][] = ['cell' => $cell, 'text' => $text];
            }
        }

        return $byRow;
    }

    private function cellText(Worksheet $sheet, int $column, int $row): string
    {
        $coordinate = Coordinate::stringFromColumnIndex($column).$row;

        if (! $sheet->cellExists($coordinate)) {
            return '';
        }

        return $this->value($sheet->getCell($coordinate));
    }

    private function value(Cell $cell): string
    {
        $value = $cell->isFormula() ? $cell->getOldCalculatedValue() : $cell->getValue();

        return match (true) {
            $value instanceof RichText => $value->getPlainText(),
            is_bool($value) => $value ? 'Yes' : 'No',
            default => (string) $value,
        };
    }

    // ── Text ─────────────────────────────────────────────────────────

    /** One line: non-breaking spaces, tabs, breaks and runs collapsed. */
    public static function line(?string $value): string
    {
        $value = str_replace(["\xc2\xa0", "\xe2\x80\x8b"], [' ', ''], (string) $value);

        return trim(preg_replace('/\s+/u', ' ', $value));
    }

    /** Several lines kept, each cleaned; no more than one blank between. */
    public static function block(?string $value): string
    {
        $lines = array_map(self::line(...), preg_split('/\r\n|\r|\n/', (string) $value));

        return trim(preg_replace('/\n{3,}/', "\n\n", implode("\n", $lines)));
    }

    /** What two spellings must share to be the same words. */
    public static function fold(?string $value): string
    {
        return mb_strtolower(self::line($value));
    }

    /** Process numbers match whatever their spacing or case. */
    public static function key(?string $value): string
    {
        return mb_strtoupper(preg_replace('/\s+/u', '', self::line($value)));
    }

    /** @return array<int, string> every field, in the client's column order (A–Y) */
    public static function fieldNames(): array
    {
        return array_keys(self::HEADERS);
    }

    /** @return array<int, string> the assertion fields, in matrix order */
    public static function assertionFields(): array
    {
        return array_keys(RacmLine::ASSERTIONS);
    }
}

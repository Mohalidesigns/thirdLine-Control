<?php

namespace App\Services;

use App\Models\Control;
use App\Models\RacmImportRow;
use App\Models\RacmLine;
use App\Models\Tenant;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * CR-05 phase 3: the matrix back out in the client's own layout — headings
 * on row 7, data from row 8, columns A–Y — so it reads back through
 * RacmWorkbookReader unchanged. What the platform adds follows after Y.
 *
 * Columns X and Y are this platform's conclusions. What the client stated
 * about itself is a separate pair of columns and is never shown as tested.
 */
class RacmExportService
{
    private const CLIENT_HEADINGS = [
        'FSLI', 'Process Number', 'Process Name', 'Process/Control Owner', 'Risk Name', 'Risk Description',
        'Control Objective', 'Completeness', 'Accuracy', 'Classification', 'Existence & Occurrence',
        'Rights and Obligations', 'Valuation or Allocation', 'Presentation & Disclosure', 'Control #',
        'Control Description', 'Control Frequency', 'Control Significance', 'Control Type', 'Control Method',
        'IT Dependencies (names of application)', 'Fraud Control?', 'Key Spreadsheet?', 'Control Design Gap',
        'Control Operating Effectiveness',
    ];

    private const OWN_HEADINGS = [
        'System Control Ref', 'System Risk Ref', 'Legal Entities', 'Control Status', 'Test Frequency',
        'Client-stated Design', 'Client-stated Operating Effectiveness',
    ];

    private const WIDTHS = [
        'FSLI' => 24, 'Process Name' => 24, 'Process/Control Owner' => 24, 'Risk Name' => 32, 'Risk Description' => 40,
        'Control Objective' => 40, 'Control Description' => 60, 'IT Dependencies (names of application)' => 24,
        'Legal Entities' => 28, 'Client-stated Operating Effectiveness' => 24,
    ];

    /** @param Collection<int, RacmLine> $lines */
    public function stream(Collection $lines, Tenant $tenant): StreamedResponse
    {
        $book = $this->build($lines, $tenant);

        return new StreamedResponse(function () use ($book) {
            (new Xlsx($book))->save('php://output');
        }, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="Risk and Control Matrix '.now()->toDateString().'.xlsx"',
        ]);
    }

    /** @param Collection<int, RacmLine> $lines */
    public function build(Collection $lines, Tenant $tenant): Spreadsheet
    {
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet()->setTitle(RacmWorkbookReader::MASTER);
        $headings = [...self::CLIENT_HEADINGS, ...self::OWN_HEADINGS];
        $last = Coordinate::stringFromColumnIndex(count($headings));
        $stated = $this->stated((int) $tenant->id);

        $sheet->setCellValue('A1', 'RISK & CONTROL MATRIX');
        $sheet->setCellValue('A2', 'Company');
        $sheet->setCellValueExplicit('E2', $tenant->name, DataType::TYPE_STRING);
        $sheet->setCellValue('A3', 'Exported');
        $sheet->setCellValue('E3', now()->toDayDateTimeString());
        $sheet->setCellValue('H6', 'Assertions');
        $sheet->mergeCells('H6:N6');

        $row = 7;
        $this->write($sheet, $row, $headings);

        foreach ($lines as $line) {
            $this->write($sheet, ++$row, $this->values($line, $stated->get(RacmWorkbookReader::key($line->process_ref))));
        }

        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $sheet->getStyle('H6:N6')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle("A7:{$last}7")->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
        $sheet->getStyle("A7:{$last}7")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('1A365D');
        $sheet->getStyle("A7:{$last}{$row}")->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_TOP);
        $sheet->getStyle("A7:{$last}{$row}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('D9D9D9');
        $sheet->getStyle("H8:N{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        foreach ($headings as $i => $heading) {
            $sheet->getColumnDimensionByColumn($i + 1)->setWidth(self::WIDTHS[$heading] ?? 16);
        }

        $sheet->freezePane('C8');
        $sheet->setAutoFilter("A7:{$last}{$row}");
        $sheet->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)->setFitToWidth(1)->setFitToHeight(0);
        $sheet->getPageSetup()->setRowsToRepeatAtTopByStartAndEnd(7, 7);

        return $book;
    }

    /** Always text: a risk named "=HYPERLINK(...)" must not become a formula. */
    private function write($sheet, int $row, array $values): void
    {
        foreach ($values as $i => $value) {
            if ($value !== null && $value !== '') {
                $sheet->setCellValueExplicit(Coordinate::stringFromColumnIndex($i + 1).$row, (string) $value, DataType::TYPE_STRING);
            }
        }
    }

    private function values(RacmLine $line, ?RacmImportRow $stated): array
    {
        $control = $line->control;
        $risk = $line->risk;
        $parsed = $stated?->parsed ?? [];

        return [
            $line->financialStatementItem?->name,
            $line->process_ref,
            $line->process_name,
            $control?->owner_role ?: $control?->owner?->name,
            $risk?->title,
            $risk?->description,
            $control?->objective,
            ...array_map(fn (string $column) => $line->{$column} ? 'X' : null, array_keys(RacmLine::ASSERTIONS)),
            // The client's number, never ours in its place.
            $line->control_number,
            $control?->description,
            $control?->frequency_label,
            $control ? ($control->is_key_control ? 'Key' : 'Non-key') : null,
            $control?->type,
            $control?->nature === 'Hybrid' ? 'Semi-Automated' : $control?->nature,
            $this->applications($control, $parsed),
            match ($control?->is_fraud_control) {
                true => 'Yes', false => 'No', default => null
            },
            $control?->key_spreadsheet,
            $control?->design_effectiveness,
            $control?->operating_effectiveness,
            $control?->control_ref,
            $risk?->code,
            $control?->legalEntities->pluck('legal_name')->sort()->implode(', '),
            $control?->trashed() ? 'Deleted' : $control?->status,
            $control?->test_frequency,
            $parsed['design'] ?? null,
            isset($parsed['operating_note'])
                ? ($parsed['operating'] ?? 'Not Tested').' — '.$parsed['operating_note']
                : ($parsed['operating_raw'] ?? null),
        ];
    }

    /** "N/A" only where the client said so; nothing recorded is not an answer. */
    private function applications(?Control $control, array $parsed): ?string
    {
        $names = $control?->itApplications->pluck('name')->sort()->implode(', ');

        return $names ?: (($parsed['applications'] ?? null) === [] ? 'N/A' : null);
    }

    /** @return Collection<string, RacmImportRow> what the last committed workbook said, by process */
    private function stated(int $tenantId): Collection
    {
        return RacmImportRow::query()
            ->whereHas('import', fn ($q) => $q->withoutGlobalScopes()->where('tenant_id', $tenantId)->where('status', 'Committed'))
            ->orderBy('id')->get(['id', 'process_key', 'parsed'])->keyBy('process_key');
    }
}

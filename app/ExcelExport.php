<?php

namespace App;

use Closure;
use DateTimeImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ExcelExport
{
    private const LIMIT = 1500;
    private const MONEY = '₱#,##0.00';

    public static function stock(Builder $query, string $report, array $filters): StreamedResponse|RedirectResponse
    {
        return self::download(...ReportSheets::stock($query, $report, $filters));
    }

    public static function download(Builder $query, string $report, array $filters, array $headers,
        Closure $row, array $numericColumns = [], ?Closure $decorate = null): StreamedResponse|RedirectResponse
    {
        $filters = array_filter(array_diff_key($filters, array_flip(['export', 'print', 'per_page'])), fn ($v) => $v !== null && $v !== '');
        $now = now('Asia/Manila');
        $reportUrl = url()->query(request()->url(), $filters);
        $problem = app(ExcelRuntime::class)->problem();
        if ($problem !== null) {
            Log::error('Excel export dependencies unavailable', [
                'report' => $report, 'reason' => $problem, 'php' => PHP_VERSION, 'ini' => php_ini_loaded_file(),
            ]);

            return redirect($reportUrl)->withErrors(['export' => 'Excel export is unavailable on this server: '.$problem]);
        }

        // Finish generating the archive before sending any download headers.
        $bufferLevel = ob_get_level();
        ob_start();
        try {
            $file = tmpfile();
            if ($file === false) {
                throw new \RuntimeException('Cannot open a temporary workbook file.');
            }
            self::writeWorkbook($file, $query, $report, $filters, $headers, $row, $numericColumns, $now, $decorate);
            $length = ftell($file);
            if (! $length || ! rewind($file)) {
                throw new \RuntimeException('The workbook writer produced no readable output.');
            }
        } catch (ValidationException $e) {
            return redirect($reportUrl)->withErrors($e->errors());
        } catch (\Throwable $e) {
            Log::error('Excel workbook generation failed', ['report' => $report, 'exception' => $e]);

            return redirect($reportUrl)->withErrors(['export' => 'The Excel file could not be generated. Please try again or contact your administrator.']);
        } finally {
            while (ob_get_level() > $bufferLevel) {
                ob_end_clean();
            }
        }

        // The web SAPI may already be buffering stray output. Leave CLI/test capture intact.
        if (PHP_SAPI !== 'cli') {
            while (ob_get_level() && (ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE)) {
                ob_end_clean();
            }
        }

        return response()->streamDownload(function () use ($file, $length, $report, $filters) {
            try {
                if (fpassthru($file) === $length && ! connection_aborted()) {
                    Inventory::audit('excel_export', 'reports', null, ['report' => $report, 'format' => 'xlsx', 'filters' => $filters]);
                } else {
                    Log::error('Excel workbook transfer incomplete', ['report' => $report]);
                }
            } finally {
                fclose($file);
            }
        }, 'medcare-'.$report.'-'.$now->format('Y-m-d').'.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Length' => (string) $length,
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private static function writeWorkbook($file, Builder $query, string $report, array $filters, array $headers,
        Closure $row, array $numericColumns, \DateTimeInterface $now, ?Closure $decorate = null): void
    {
        $book = new Spreadsheet;
        try {
            self::writeSheet($book->getActiveSheet(), compact('query','report','filters','headers','row','numericColumns','decorate'), $now);
            (new Xlsx($book))->save($file);
        } finally {
            $book->disconnectWorksheets();
        }
    }

    public static function writeSheet(Worksheet $sheet, array $spec, \DateTimeInterface $now,
        int $limit = self::LIMIT, bool $truncate = false, ?ExportBudget $budget = null): array
    {
        extract($spec, EXTR_SKIP);
        $title = $spec['title'] ?? ucwords(str_replace('-', ' ', $report));
        $stock = in_array($report, ['stock-summary', 'inventory-items'], true);
        if ($stock) {
            $headers[] = 'Availability note';
        }
        $sheet->setTitle($title);
        $total = $truncate ? ($spec['total'] ?? (clone $query)->count()) : null;
        $last = Coordinate::stringFromColumnIndex(count($headers));
        $applied = [];
        foreach ($filters as $key => $value) {
            $applied[] = $key === 'near_expiry_days' ? 'Near-expiry window: '.$value.' days' : ucfirst($key).' = '.$value;
        }
        $labels = ['Davao MedCare Inventory System', $title, 'Generated '.$now->format('Y-m-d H:i:s').' (Davao)',
            'Generated by '.auth()->user()->username, 'Filters applied: '.(implode(', ', $applied) ?: 'All records')];
        foreach ($labels as $i => $label) {
            $n = $i + 1;
            $sheet->mergeCells("A$n:$last$n")->setCellValueExplicit("A$n", $label, DataType::TYPE_STRING);
        }
        $sheet->getStyle('A1:A2')->getFont()->setBold(true)->setSize(14);
        $sheet->getStyle('A5')->getAlignment()->setWrapText(true);
        $sheet->getRowDimension(5)->setRowHeight(45);
        foreach ($headers as $i => $header) {
            $col = Coordinate::stringFromColumnIndex($i + 1);
            $sheet->setCellValueExplicit($col.'7', $header, DataType::TYPE_STRING);
            $sheet->getColumnDimension($col)->setWidth(in_array($i, $numericColumns, true) ? 19 : 32);
        }
        $sheet->getStyle("A7:{$last}7")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '087868']],
            'alignment' => ['wrapText' => true],
        ]);
        $sheet->getRowDimension(7)->setRowHeight(30);
        $sheet->freezePane('A8');
        $line = 7;
        $value = '0';
        $records = $spec['records'] ?? $query->lazy(250)->chunk(250)->flatMap(fn ($chunk) =>
            $decorate ? $decorate(collect($chunk->all())) : $chunk);
        foreach ($records as $record) {
            if ($line - 7 >= $limit) {
                if ($truncate) break;
                throw ValidationException::withMessages(['export' => 'Excel supports up to 1,500 matching rows. Narrow the filters.']);
            }
            $budget?->check();
            $line++;
            $cells = $row($record);
            if ($stock) {
                $difference = $record->on_hand - $record->available;
                $cells[] = $difference ? "$difference units unavailable for issue. ".($record->active
                    ? 'Check quarantine and batch expiry eligibility.' : 'Item is inactive.') : '';
                // Use the full query value before display rounding, just as the stock summary does.
                $raw = is_float($record->value) ? sprintf('%.6F', $record->value) : (string) $record->value;
                $value = bcadd($value, $raw, 6);
                if ($record->available <= $record->reorder_level) {
                    $color = (int) $record->available === 0 ? 'FCE3E2' : 'FFF1CF';
                    $sheet->getStyle("A$line:$last$line")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($color);
                }
            }
            foreach ($cells as $i => $cell) {
                self::cell($sheet, Coordinate::stringFromColumnIndex($i + 1).$line,
                    $headers[$i], $cell, in_array($i, $numericColumns, true));
            }
        }
        $sheet->setAutoFilter("A7:$last$line");
        if ($line > 7) {
            $sheet->getStyle("A8:$last$line")->getAlignment()->setWrapText(true);
        }
        if ($stock) {
            $end = $line + 1;
            $sheet->setCellValue("A$end", 'Item count')->setCellValue("B$end", $line - 7);
            $sheet->setCellValue("I$end", 'Total value (PHP)');
            self::cell($sheet, "J$end", 'Value (PHP)', self::money($value), true);
            $sheet->getStyle("A$end:$last$end")->getFont()->setBold(true);
        }
        $sheet->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)->setFitToWidth(1)
            ->setFitToHeight(0)->setRowsToRepeatAtTopByStartAndEnd(7, 7);
        $sheet->getHeaderFooter()->setOddFooter('&RPage &P of &N');
        if ($truncate && $total > $limit) {
            $noteRow = $line + ($stock ? 2 : 1);
            $shown = NumberFormat::qty($limit);
            $matching = NumberFormat::qty($total);
            $sheet->setCellValueExplicit("A$noteRow",
                "Showing the first $shown of $matching rows. Narrow the date range to see the rest.", DataType::TYPE_STRING);
        }
        return ['rows'=>$line - 7, 'total'=>$total ?? $line - 7, 'truncated'=>$truncate && $total > $limit];
    }

    public static function money(string|int|float $value): string
    {
        $decimal = is_float($value) ? sprintf('%.6F', $value) : (string) $value;

        return bcadd($decimal, bccomp($decimal, '0', 6) < 0 ? '-0.005' : '0.005', 2);
    }

    private static function cell(Worksheet $sheet, string $address, string $header, mixed $value, bool $numeric): void
    {
        if ($numeric) {
            $sheet->setCellValueExplicit($address, $value, DataType::TYPE_NUMERIC);
            $format = str_ends_with($header, '(PHP)') ? self::MONEY : '0';
        } elseif ($value && in_array($header, ['Date', 'Expiry', 'Time'], true)) {
            $sheet->setCellValueExplicit($address, Date::PHPToExcel(new DateTimeImmutable($value)), DataType::TYPE_NUMERIC);
            $format = $header === 'Time' ? 'yyyy-mm-dd hh:mm:ss' : 'yyyy-mm-dd';
        } else {
            $sheet->setCellValueExplicit($address, (string) $value, DataType::TYPE_STRING);
            return;
        }
        $sheet->getStyle($address)->getNumberFormat()->setFormatCode($format);
    }
}

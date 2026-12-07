<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Hr\Services\Capture;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Modules\Hr\Enums\BatchImportStatus;
use Modules\Hr\Enums\CaptureMethod;
use Modules\Hr\Enums\PunchType;
use Modules\Hr\Models\HrAttendanceBatchImport;
use Modules\Hr\Models\HrEmployee;
use SimpleXMLElement;
use ZipArchive;

final class BatchAttendanceImportService
{
    private const MAX_ROWS = 10000;

    private const MAX_WORKBOOK_PART_BYTES = 12 * 1024 * 1024;

    public function __construct(
        private readonly AttendanceCaptureAdapterManager $adapterManager,
    ) {}

    /**
     * Phase 1: Dry run preview validation (supports CSV/TSV content or Excel .xlsx file path).
     *
     * @return array{
     *     total_rows: int,
     *     valid_rows: int,
     *     invalid_rows: int,
     *     rows: list<array<string, mixed>>,
     *     error_summary: list<string>
     * }
     */
    public function preview(int $tenantId, string $csvContent, ?string $filePath = null, ?int $organizationUnitId = null): array
    {
        $parsed = ($filePath !== null && $this->isXlsxFile($filePath))
            ? $this->parseXlsx($filePath)
            : $this->parseCsv($csvContent);
        $total = count($parsed);
        if ($total > self::MAX_ROWS) {
            throw new InvalidArgumentException('Split the file into batches of at most '.self::MAX_ROWS.' attendance rows.');
        }
        $validCount = 0;
        $invalidCount = 0;
        $validatedRows = [];
        $errorSummary = [];

        // Preload tenant employees
        $employeesByNumber = HrEmployee::query()
            ->forTenant($tenantId, $organizationUnitId)
            ->select(['id', 'employee_number', 'display_name'])
            ->get()
            ->keyBy(static fn (HrEmployee $e) => mb_strtoupper(trim((string) $e->employee_number)));

        foreach ($parsed as $index => $row) {
            $rowNum = $index + 2; // Accounting for 1-based index and header
            $errors = [];

            $empCode = mb_strtoupper(trim((string) ($row['employee_code'] ?? $row['employee_number'] ?? '')));
            $date = $this->normalizeImportDate(trim((string) ($row['date'] ?? '')));
            $time = $this->normalizeImportTime(trim((string) ($row['time'] ?? $row['punch_time'] ?? '')));
            $typeStr = strtolower(trim((string) ($row['punch_type'] ?? 'in')));
            $notes = trim((string) ($row['notes'] ?? ''));

            if ($empCode === '') {
                $errors[] = "Row {$rowNum}: Missing employee code.";
            } elseif (! isset($employeesByNumber[$empCode])) {
                $errors[] = "Row {$rowNum}: Employee code [{$empCode}] not found.";
            }

            if ($date === '') {
                $errors[] = "Row {$rowNum}: Missing punch date.";
            } elseif (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $parts) !== 1
                || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
                $errors[] = "Row {$rowNum}: Invalid date format [{$date}]. Use YYYY-MM-DD.";
            }

            if ($time === '') {
                $errors[] = "Row {$rowNum}: Missing punch time.";
            } elseif (preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/D', $time) !== 1) {
                $errors[] = "Row {$rowNum}: Invalid time format [{$time}]. Use HH:MM or HH:MM:SS.";
            }

            $punchType = PunchType::tryFrom($typeStr);
            if ($punchType === null) {
                $errors[] = "Row {$rowNum}: Invalid punch type [{$typeStr}]. Allowed: ".implode(', ', array_column(PunchType::cases(), 'value')).'.';
            }

            if (mb_strlen($notes) > 200) {
                $errors[] = "Row {$rowNum}: Notes must be at most 200 characters.";
            }

            $isValid = empty($errors);
            if ($isValid) {
                $validCount++;
            } else {
                $invalidCount++;
                foreach ($errors as $e) {
                    $errorSummary[] = $e;
                }
            }

            $validatedRows[] = [
                'row_number' => $rowNum,
                'employee_code' => $empCode,
                'employee_name' => isset($employeesByNumber[$empCode]) ? $employeesByNumber[$empCode]->display_name : null,
                'employee_id' => isset($employeesByNumber[$empCode]) ? $employeesByNumber[$empCode]->id : null,
                'date' => $date,
                'time' => $time,
                'punch_type' => $typeStr,
                'notes' => $notes,
                'is_valid' => $isValid,
                'errors' => $errors,
            ];
        }

        return [
            'total_rows' => $total,
            'valid_rows' => $validCount,
            'invalid_rows' => $invalidCount,
            'rows' => $validatedRows,
            'error_summary' => $errorSummary,
        ];
    }

    /**
     * Phase 2: Atomic commit of validated batch.
     */
    public function commit(int $tenantId, ?int $userId, string $fileName, string $csvContent, ?string $filePath = null, ?int $organizationUnitId = null): HrAttendanceBatchImport
    {
        $preview = $this->preview($tenantId, $csvContent, $filePath, $organizationUnitId);
        if ($preview['invalid_rows'] > 0) {
            throw new InvalidArgumentException(
                'Batch import contains '.count($preview['error_summary']).' validation errors. Review errors and correct the file.',
            );
        }

        if ($preview['valid_rows'] === 0) {
            throw new InvalidArgumentException('Batch import file contains no valid attendance rows.');
        }

        $batchNumber = 'IMP-'.CarbonImmutable::now()->format('YmdHis').'-'.bin2hex(random_bytes(3));

        $rows = $preview['rows'];
        usort($rows, static fn (array $a, array $b): int => [$a['employee_id'], $a['date'], $a['time']] <=> [$b['employee_id'], $b['date'], $b['time']]);

        return DB::transaction(function () use ($tenantId, $userId, $fileName, $rows, $batchNumber): HrAttendanceBatchImport {
            $batchRecord = HrAttendanceBatchImport::create([
                'tenant_id' => $tenantId,
                'batch_number' => $batchNumber,
                'imported_by_user_id' => ($userId !== null && $userId > 0) ? $userId : null,
                'file_name' => $fileName,
                'total_rows' => count($rows),
                'processed_rows' => 0,
                'skipped_rows' => 0,
                'failed_rows' => 0,
                'status' => BatchImportStatus::Pending,
            ]);

            $processed = 0;
            $skipped = 0;

            foreach ($rows as $row) {
                $punchTime = CarbonImmutable::parse("{$row['date']} {$row['time']}");
                $punchType = PunchType::from($row['punch_type']);
                $idempotency = hash('sha256', "import:{$tenantId}:{$row['employee_id']}:{$punchType->value}:{$punchTime->toDateTimeString()}");

                $punch = $this->adapterManager->capture($tenantId, CaptureMethod::FileUpload, [
                    'employee_id' => (int) $row['employee_id'],
                    'punch_type' => $punchType,
                    'punch_time' => $punchTime->toDateTimeString(),
                    'notes' => "Imported via batch [{$batchNumber}]. ".(string) $row['notes'],
                    'idempotency_hash' => $idempotency,
                ]);

                if ($punch->wasRecentlyCreated && ! $punch->is_ignored) {
                    $processed++;
                } else {
                    $skipped++;
                }
            }

            $batchRecord->update([
                'processed_rows' => $processed,
                'skipped_rows' => $skipped,
                'status' => BatchImportStatus::Imported,
            ]);

            return $batchRecord->refresh();
        }, attempts: 3);
    }

    private function normalizeImportDate(string $value): string
    {
        if ($value === '' || ! is_numeric($value)) {
            return $value;
        }

        $serial = (float) $value;
        if ($serial < 1.0 || $serial >= 2958466 || (int) $serial === 60) {
            return $value;
        }

        // Excel 1900 date system (with 1900 leap-year bug offset: day 0 = 1899-12-30)
        $days = (int) floor($serial);

        return CarbonImmutable::create(1899, 12, $days < 60 ? 31 : 30, 0, 0, 0, 'UTC')
            ->addDays($days)
            ->toDateString();
    }

    private function normalizeImportTime(string $value): string
    {
        if ($value === '' || ! is_numeric($value)) {
            return $value;
        }

        $serial = (float) $value;
        if ($serial < 0.0 || $serial >= 2958466) {
            return $value;
        }

        $fraction = $serial - floor($serial);
        $seconds = (int) round($fraction * 86400);
        if ($seconds >= 86400) {
            $seconds = 86399;
        }

        $hours = intdiv($seconds, 3600);
        $minutes = intdiv($seconds % 3600, 60);
        $secs = $seconds % 60;

        return sprintf('%02d:%02d:%02d', $hours, $minutes, $secs);
    }

    private function isXlsxFile(string $filePath): bool
    {
        if (! is_file($filePath)) {
            return false;
        }

        $handle = fopen($filePath, 'rb');
        if ($handle === false) {
            return false;
        }

        $magic = fread($handle, 4);
        fclose($handle);

        return $magic === "PK\x03\x04";
    }

    /**
     * Parse the first worksheet of an Excel .xlsx file into associative rows.
     *
     * @return list<array<string, string>>
     */
    private function parseXlsx(string $filePath): array
    {
        if (! class_exists(ZipArchive::class)) {
            throw new InvalidArgumentException('Excel (.xlsx) import requires the PHP zip extension.');
        }

        $zip = new ZipArchive;
        if ($zip->open($filePath) !== true) {
            throw new InvalidArgumentException('Unable to open Excel (.xlsx) file.');
        }

        try {
            $sharedStrings = [];
            $sharedXml = $this->readWorkbookPart($zip, 'xl/sharedStrings.xml');
            if ($sharedXml !== false) {
                $sst = @simplexml_load_string($sharedXml, options: LIBXML_NONET);
                if ($sst instanceof SimpleXMLElement) {
                    foreach ($sst->si as $si) {
                        if (isset($si->t)) {
                            $sharedStrings[] = (string) $si->t;
                        } else {
                            $text = '';
                            foreach ($si->r as $run) {
                                $text .= (string) $run->t;
                            }
                            $sharedStrings[] = $text;
                        }
                    }
                }
            }

            $workbookXml = $this->readWorkbookPart($zip, 'xl/workbook.xml');
            $workbook = $workbookXml === false ? null : @simplexml_load_string($workbookXml, options: LIBXML_NONET);
            $uses1904Dates = $workbook instanceof SimpleXMLElement
                && in_array((string) $workbook->workbookPr['date1904'], ['1', 'true'], true);
            $sheetXml = $this->readWorkbookPart($zip, $this->firstWorksheetPath($zip, $workbook ?: null));
            if ($sheetXml === false) {
                throw new InvalidArgumentException('Excel (.xlsx) file does not contain worksheet 1.');
            }

            $sheet = @simplexml_load_string($sheetXml, options: LIBXML_NONET);
            if (! $sheet instanceof SimpleXMLElement || ! isset($sheet->sheetData->row)) {
                return [];
            }

            $rawRows = [];
            foreach ($sheet->sheetData->row as $rowNode) {
                if (count($rawRows) > self::MAX_ROWS) {
                    throw new InvalidArgumentException('Split the workbook into smaller attendance batches.');
                }
                $rowCells = [];
                foreach ($rowNode->c as $cell) {
                    $ref = (string) $cell['r'];
                    $colLetters = preg_replace('/\d+/', '', $ref) ?: 'A';
                    $colIdx = $this->columnLettersToIndex($colLetters);
                    if ($colIdx >= 64) {
                        throw new InvalidArgumentException('The attendance worksheet must use the first 64 columns.');
                    }
                    $type = (string) $cell['t'];

                    if ($type === 's') {
                        $idx = (int) $cell->v;
                        $value = $sharedStrings[$idx] ?? '';
                    } elseif ($type === 'inlineStr') {
                        $value = (string) ($cell->is->t ?? '');
                    } else {
                        $value = (string) ($cell->v ?? '');
                    }

                    $rowCells[$colIdx] = trim($value);
                }

                if ($rowCells !== []) {
                    ksort($rowCells);
                    $maxCol = max(array_keys($rowCells));
                    $normalized = [];
                    for ($i = 0; $i <= $maxCol; $i++) {
                        $normalized[] = $rowCells[$i] ?? '';
                    }
                    $rawRows[] = $normalized;
                }
            }

            if ($rawRows === []) {
                return [];
            }

            $headers = array_map(static fn (string $h): string => strtolower(trim($h)), array_shift($rawRows));
            $rows = [];
            foreach ($rawRows as $values) {
                if (implode('', $values) === '') {
                    continue;
                }
                $row = [];
                foreach ($headers as $i => $header) {
                    $row[$header] = $values[$i] ?? '';
                }
                if ($uses1904Dates && isset($row['date']) && is_numeric($row['date'])) {
                    $serial = (float) $row['date'];
                    if ($serial >= 0 && $serial < 2957004) {
                        $row['date'] = $this->normalizeImportDate((string) ($serial + 1462));
                    } else {
                        $row['date'] = '';
                    }
                }
                $rows[] = $row;
            }

            return $rows;
        } finally {
            $zip->close();
        }
    }

    private function firstWorksheetPath(ZipArchive $zip, ?SimpleXMLElement $workbook): string
    {
        if ($workbook === null || ! isset($workbook->sheets->sheet[0])) {
            return 'xl/worksheets/sheet1.xml';
        }

        $firstSheet = $workbook->sheets->sheet[0];
        $attribute = (string) $firstSheet->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
        $relXml = $this->readWorkbookPart($zip, 'xl/_rels/workbook.xml.rels');
        $relationships = $relXml === false ? null : @simplexml_load_string($relXml, options: LIBXML_NONET);
        foreach ($relationships?->Relationship ?? [] as $relation) {
            if ((string) $relation['Id'] !== $attribute || ! str_ends_with((string) $relation['Type'], '/worksheet')) {
                continue;
            }
            $target = preg_replace('#^/?xl/#', '', (string) $relation['Target']);
            if (preg_match('#^worksheets/[a-zA-Z0-9_.-]+\.xml$#D', $target) === 1) {
                return 'xl/'.$target;
            }
        }

        throw new InvalidArgumentException('The first Excel worksheet could not be read.');
    }

    private function readWorkbookPart(ZipArchive $zip, string $name): string|false
    {
        $part = $zip->getFromName($name, self::MAX_WORKBOOK_PART_BYTES + 1);
        if ($part !== false && strlen($part) > self::MAX_WORKBOOK_PART_BYTES) {
            throw new InvalidArgumentException('The Excel worksheet is too large. Split it into smaller attendance batches.');
        }

        return $part;
    }

    private function columnLettersToIndex(string $letters): int
    {
        $letters = strtoupper($letters);
        $index = 0;
        $length = strlen($letters);
        for ($i = 0; $i < $length; $i++) {
            $index = ($index * 26) + (ord($letters[$i]) - ord('A') + 1);
        }

        return max(0, $index - 1);
    }

    /**
     * @return list<array<string, string>>
     */
    private function parseCsv(string $content): array
    {
        $content = ltrim(str_starts_with($content, "\xEF\xBB\xBF") ? substr($content, 3) : $content);
        $stream = fopen('php://temp', 'w+b');
        try {
            fwrite($stream, $content);
            rewind($stream);
            $firstLine = fgets($stream);
            if ($firstLine === false) {
                return [];
            }
            $delimiter = str_contains($firstLine, "\t") ? "\t" : ',';
            rewind($stream);
            $headers = array_map(static fn ($header): string => strtolower(trim((string) $header)), fgetcsv($stream, separator: $delimiter, escape: ''));

            $rows = [];
            while (($values = fgetcsv($stream, separator: $delimiter, escape: '')) !== false) {
                if (trim(implode('', $values)) === '') {
                    continue;
                }
                $row = [];
                foreach ($headers as $column => $header) {
                    $row[$header] = trim((string) ($values[$column] ?? ''));
                }
                $rows[] = $row;
                if (count($rows) > self::MAX_ROWS) {
                    throw new InvalidArgumentException('Split the file into smaller attendance batches.');
                }
            }

            return $rows;
        } finally {
            fclose($stream);
        }
    }
}

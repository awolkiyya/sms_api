<?php

namespace App\Modules\Import\Readers;

use DateTimeInterface;
use Generator;
use OpenSpout\Reader\XLSX\Reader;
use RuntimeException;
use Throwable;

class XlsxImportReader implements ImportFileReaderInterface
{
    public function supports(string $filePath): bool
    {
        return strtolower(pathinfo($filePath, PATHINFO_EXTENSION)) === 'xlsx';
    }

    /**
     * Read headers from the first worksheet.
     *
     * Works even if the worksheet contains only headers.
     *
     * @return array<int, string>
     */
    public function readHeaders(string $filePath): array
    {
        $this->assertReadableFile($filePath);

        $reader = new Reader();
        $opened = false;

        try {
            $reader->open($filePath);
            $opened = true;

            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    $values = $this->trimTrailingEmptyCells(
                        $this->normalizeValues($row->toArray())
                    );

                    if ($this->isEmptyRow($values)) {
                        continue;
                    }

                    return $this->normalizeHeaders($values);
                }

                throw new RuntimeException(
                    'The XLSX worksheet does not contain a header row.'
                );
            }

            throw new RuntimeException(
                'The XLSX file does not contain a worksheet.'
            );
        } catch (Throwable $exception) {
            if ($exception instanceof RuntimeException) {
                throw $exception;
            }

            throw new RuntimeException(
                'Unable to read XLSX headers: '
                . $exception->getMessage(),
                previous: $exception
            );
        } finally {
            if ($opened) {
                $reader->close();
            }
        }
    }

    /**
     * Stream rows from the first worksheet.
     *
     * @return Generator<int, array{
     *     row_number: int,
     *     data: array<string, mixed>
     * }>
     */
    public function read(string $filePath): Generator
    {
        $this->assertReadableFile($filePath);

        $reader = new Reader();
        $opened = false;

        try {
            $reader->open($filePath);
            $opened = true;

            $worksheetFound = false;

            foreach ($reader->getSheetIterator() as $sheet) {
                $worksheetFound = true;

                $headers = null;
                $fallbackRowNumber = 0;

                foreach ($sheet->getRowIterator() as $row) {
                    $fallbackRowNumber++;

                    $rowNumber = method_exists($row, 'getRowIndex')
                        ? $row->getRowIndex()
                        : $fallbackRowNumber;

                    $values = $this->trimTrailingEmptyCells(
                        $this->normalizeValues($row->toArray())
                    );

                    if ($this->isEmptyRow($values)) {
                        continue;
                    }

                    if ($headers === null) {
                        $headers = $this->normalizeHeaders($values);

                        continue;
                    }

                    /*
                     * Reject rows containing actual data beyond
                     * the number of header columns.
                     */
                    if (count($values) > count($headers)) {
                        throw new RuntimeException(
                            "XLSX row {$rowNumber} contains more "
                            . 'columns than the header row.'
                        );
                    }

                    $data = [];

                    foreach ($headers as $index => $header) {
                        if ($header === '') {
                            continue;
                        }

                        $data[$header] = $values[$index] ?? null;
                    }

                    yield [
                        'row_number' => $rowNumber,
                        'data' => $data,
                    ];
                }

                if ($headers === null) {
                    throw new RuntimeException(
                        'The XLSX worksheet does not contain a header row.'
                    );
                }

                // Only the first worksheet is used.
                break;
            }

            if (!$worksheetFound) {
                throw new RuntimeException(
                    'The XLSX file does not contain a worksheet.'
                );
            }
        } catch (Throwable $exception) {
            if ($exception instanceof RuntimeException) {
                throw $exception;
            }

            throw new RuntimeException(
                'Unable to read XLSX file: '
                . $exception->getMessage(),
                previous: $exception
            );
        } finally {
            if ($opened) {
                $reader->close();
            }
        }
    }

    /**
     * Validate that the file is an accessible XLSX file.
     */
    private function assertReadableFile(string $filePath): void
    {
        if (!$this->supports($filePath)) {
            throw new RuntimeException(
                'The supplied file is not an XLSX file.'
            );
        }

        if (!is_file($filePath) || !is_readable($filePath)) {
            throw new RuntimeException(
                'The XLSX file does not exist or cannot be read.'
            );
        }
    }

    /**
     * Normalize XLSX cell values.
     *
     * Values are converted to strings to keep identifier handling
     * consistent with CSV imports.
     *
     * @param array<int, mixed> $values
     * @return array<int, string|null>
     */
    private function normalizeValues(array $values): array
    {
        return array_map(
            fn ($value) => $this->normalizeCellValue($value),
            $values
        );
    }

    /**
     * Remove trailing empty cells while preserving empty cells
     * between populated columns.
     *
     * This prevents OpenSpout's trailing empty cells from causing
     * false column-count validation errors.
     *
     * @param array<int, string|null> $values
     * @return array<int, string|null>
     */
    private function trimTrailingEmptyCells(array $values): array
    {
        while ($values !== []) {
            $lastIndex = array_key_last($values);

            if ($values[$lastIndex] !== null) {
                break;
            }

            unset($values[$lastIndex]);
        }

        return array_values($values);
    }

    /**
     * Convert supported cell values into strings.
     */
    private function normalizeCellValue(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        if (is_scalar($value)) {
            $value = trim((string) $value);

            return $value === '' ? null : $value;
        }

        return null;
    }

    /**
     * Normalize worksheet headers.
     *
     * Business-specific aliases are handled by ImportValidationService.
     *
     * @return array<int, string>
     */
    private function normalizeHeaders(array $headers): array
    {
        $normalized = [];

        foreach ($headers as $header) {
            $header = preg_replace(
                '/^\xEF\xBB\xBF/',
                '',
                (string) $header
            );

            $header = mb_strtolower(trim($header));

            $header = preg_replace(
                '/[\s\-\.\/]+/u',
                '_',
                $header
            );

            $header = preg_replace(
                '/[^\pL\pN_]/u',
                '',
                $header
            );

            $normalized[] = trim($header, '_');
        }

        $this->assertUniqueHeaders($normalized);

        if (!in_array(
            true,
            array_map(
                static fn ($header) => $header !== '',
                $normalized
            ),
            true
        )) {
            throw new RuntimeException(
                'The XLSX worksheet does not contain valid column headers.'
            );
        }

        return $normalized;
    }

    /**
     * Reject duplicate normalized headers.
     */
    private function assertUniqueHeaders(array $headers): void
    {
        $nonEmpty = array_values(array_filter(
            $headers,
            static fn ($header) => $header !== ''
        ));

        if (
            count($nonEmpty) !==
            count(array_unique($nonEmpty))
        ) {
            throw new RuntimeException(
                'The XLSX worksheet contains duplicate column headers.'
            );
        }
    }

    /**
     * Determine whether a row contains only empty values.
     */
    private function isEmptyRow(array $row): bool
    {
        foreach ($row as $value) {
            if ($value === null) {
                continue;
            }

            if (
                is_scalar($value) &&
                trim((string) $value) !== ''
            ) {
                return false;
            }
        }

        return true;
    }
}

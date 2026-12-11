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
        return strtolower(
            pathinfo($filePath, PATHINFO_EXTENSION)
        ) === 'xlsx';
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

        $reader = new Reader();
        $opened = false;

        try {
            $reader->open($filePath);
            $opened = true;

            $worksheetFound = false;

            foreach ($reader->getSheetIterator() as $sheet) {
                $worksheetFound = true;

                $headers = null;
                $rowNumber = 0;

                foreach ($sheet->getRowIterator() as $row) {
                    $rowNumber++;

                    $values = array_map(
                        fn ($value) => $this->normalizeCellValue($value),
                        $row->toArray()
                    );

                    if ($headers === null) {
                        if ($this->isEmptyRow($values)) {
                            continue;
                        }

                        $headers = $this->normalizeHeaders($values);

                        if (empty(array_filter($headers))) {
                            throw new RuntimeException(
                                'The XLSX worksheet does not contain valid column headers.'
                            );
                        }

                        continue;
                    }

                    if ($this->isEmptyRow($values)) {
                        continue;
                    }

                    if (count($values) > count($headers)) {
                        throw new RuntimeException(
                            "XLSX row {$rowNumber} contains more columns than the header row."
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

                // Only the first worksheet is used.
                break;
            }

            if (!$worksheetFound) {
                throw new RuntimeException(
                    'The XLSX file does not contain a worksheet.'
                );
            }
        } catch (Throwable $exception) {
            throw new RuntimeException(
                'Unable to read XLSX file: ' . $exception->getMessage(),
                previous: $exception
            );
        } finally {
            if ($opened) {
                $reader->close();
            }
        }
    }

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
                '/[^a-z0-9]+/u',
                '_',
                $header
            );

            $normalized[] = trim($header, '_');
        }

        $nonEmpty = array_filter(
            $normalized,
            fn ($value) => $value !== ''
        );

        if (count($nonEmpty) !== count(array_unique($nonEmpty))) {
            throw new RuntimeException(
                'The XLSX worksheet contains duplicate column headers.'
            );
        }

        return $normalized;
    }

    private function isEmptyRow(array $row): bool
    {
        foreach ($row as $value) {
            if (
                $value !== null &&
                trim((string) $value) !== ''
            ) {
                return false;
            }
        }

        return true;
    }
}

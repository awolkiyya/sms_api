<?php

namespace App\Modules\Import\Readers;

use Generator;
use RuntimeException;
use SplFileObject;
use Throwable;

class CsvImportReader implements ImportFileReaderInterface
{
    public function supports(string $filePath): bool
    {
        return strtolower(pathinfo($filePath, PATHINFO_EXTENSION)) === 'csv';
    }

    /**
     * Read normalized headers without requiring data rows.
     *
     * @return array<int, string>
     */
    public function readHeaders(string $filePath): array
    {
        $this->assertReadableFile($filePath);

        $file = $this->openFile($filePath);

        foreach ($file as $row) {
            if ($row === false || $row === [null]) {
                continue;
            }

            $row = $this->normalizeValues($row);

            if ($this->isEmptyRow($row)) {
                continue;
            }

            return $this->normalizeHeaders($row);
        }

        throw new RuntimeException(
            'The CSV file is empty or has no header row.'
        );
    }

    /**
     * Stream CSV records without loading the entire file into memory.
     *
     * @return Generator<int, array{
     *     row_number: int,
     *     data: array<string, mixed>
     * }>
     */
    public function read(string $filePath): Generator
    {
        $this->assertReadableFile($filePath);

        $file = $this->openFile($filePath);

        $headers = null;

        foreach ($file as $rowIndex => $row) {
            if ($row === false || $row === [null]) {
                continue;
            }

            $row = $this->normalizeValues($row);

            if ($this->isEmptyRow($row)) {
                continue;
            }

            if ($headers === null) {
                $headers = $this->normalizeHeaders($row);

                continue;
            }

            if (count($row) > count($headers)) {
                throw new RuntimeException(
                    'CSV row ' . ($rowIndex + 1)
                    . ' contains more columns than the header row.'
                );
            }

            $data = [];

            foreach ($headers as $index => $header) {
                if ($header === '') {
                    continue;
                }

                $data[$header] = $row[$index] ?? null;
            }

            yield [
                'row_number' => $rowIndex + 1,
                'data' => $data,
            ];
        }

        if ($headers === null) {
            throw new RuntimeException(
                'The CSV file is empty or has no header row.'
            );
        }
    }

    /**
     * Open CSV using standard CSV escaping.
     */
    private function openFile(string $filePath): SplFileObject
    {
        if (!$this->supports($filePath)) {
            throw new RuntimeException(
                'The supplied file is not a CSV file.'
            );
        }

        try {
            $file = new SplFileObject($filePath, 'rb');

            $file->setFlags(
                SplFileObject::READ_CSV |
                SplFileObject::DROP_NEW_LINE
            );

            $file->setCsvControl(',', '"', '');

            return $file;
        } catch (Throwable $exception) {
            throw new RuntimeException(
                'Unable to open CSV file: '
                . $exception->getMessage(),
                previous: $exception
            );
        }
    }

    /**
     * Verify that the supplied file exists and is readable.
     */
    private function assertReadableFile(string $filePath): void
    {
        if (!$this->supports($filePath)) {
            throw new RuntimeException(
                'The supplied file is not a CSV file.'
            );
        }

        if (!is_file($filePath) || !is_readable($filePath)) {
            throw new RuntimeException(
                'The CSV file does not exist or cannot be read.'
            );
        }
    }

    /**
     * Normalize CSV cell values.
     *
     * CSV values are naturally strings. Keep identifiers as strings.
     */
    private function normalizeValues(array $values): array
    {
        return array_map(
            static function ($value) {
                if (!is_string($value)) {
                    return $value;
                }

                $value = trim($value);

                return $value === '' ? null : $value;
            },
            $values
        );
    }

    /**
     * Normalize column headers.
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
                'The CSV file does not contain valid column headers.'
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
                'The CSV file contains duplicate column headers.'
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

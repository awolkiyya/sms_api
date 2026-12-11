<?php

namespace App\Modules\Import\Readers;

use Generator;
use RuntimeException;
use SplFileObject;

class CsvImportReader implements ImportFileReaderInterface
{
    public function supports(string $filePath): bool
    {
        return strtolower(
            pathinfo($filePath, PATHINFO_EXTENSION)
        ) === 'csv';
    }

    /**
     * Stream CSV rows without loading the complete file into memory.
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
                'The supplied file is not a CSV file.'
            );
        }

        if (!is_file($filePath) || !is_readable($filePath)) {
            throw new RuntimeException(
                'The CSV file does not exist or cannot be read.'
            );
        }

        $file = new SplFileObject($filePath, 'rb');

        $file->setFlags(
            SplFileObject::READ_CSV |
            SplFileObject::DROP_NEW_LINE |
            SplFileObject::SKIP_EMPTY
        );

        $file->setCsvControl(',', '"', '\\');

        $headers = null;

        while (!$file->eof()) {
            $row = $file->fgetcsv();

            if ($row === false || $row === [null]) {
                continue;
            }

            $row = array_map(
                fn ($value) => is_string($value)
                    ? trim($value)
                    : $value,
                $row
            );

            if ($headers === null) {
                if ($this->isEmptyRow($row)) {
                    continue;
                }

                $headers = $this->normalizeHeaders($row);

                if (empty(array_filter($headers))) {
                    throw new RuntimeException(
                        'The CSV file does not contain valid column headers.'
                    );
                }

                continue;
            }

            if ($this->isEmptyRow($row)) {
                continue;
            }

            if (count($row) > count($headers)) {
                throw new RuntimeException(
                    'CSV row ' . ($file->key() + 1) .
                    ' contains more columns than the header row.'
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
                'row_number' => $file->key() + 1,
                'data' => $data,
            ];
        }

        if ($headers === null) {
            throw new RuntimeException(
                'The CSV file is empty or has no header row.'
            );
        }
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
                'The CSV file contains duplicate column headers.'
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

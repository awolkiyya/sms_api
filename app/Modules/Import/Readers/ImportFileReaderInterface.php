<?php

namespace App\Modules\Import\Readers;

use Generator;

interface ImportFileReaderInterface
{
    /**
     * Read rows from an import file.
     *
     * Each yielded row contains:
     * - row_number: Original spreadsheet row number.
     * - data: Associative array using normalized column headers.
     *
     * Example:
     *
     * [
     *     'row_number' => 2,
     *     'data' => [
     *         'tin' => '0012345678',
     *         'business_name' => 'Example Business',
     *         'owner_name' => 'Abebe Kebede',
     *         'phone_number' => '0912345678',
     *     ],
     * ]
     *
     * @return Generator<int, array{
     *     row_number: int,
     *     data: array<string, mixed>
     * }>
     */
    public function read(string $filePath): Generator;

    /**
     * Check whether the reader supports the supplied file.
     */
    public function supports(string $filePath): bool;
}

<?php

namespace App\Modules\Import\Readers;

use Generator;

interface ImportFileReaderInterface
{
    /**
     * Return normalized headers from the first worksheet/header row.
     *
     * Header normalization handles casing, whitespace and punctuation.
     * Business-specific aliases are handled by ImportValidationService.
     *
     * @return array<int, string>
     */
    public function readHeaders(string $filePath): array;

    /**
     * Stream rows from the import file.
     *
     * Each yielded record contains:
     * - row_number: Original physical row number.
     * - data: Associative array keyed by normalized headers.
     *
     * Values are returned as strings where possible to avoid
     * unintended type conversion of identifiers.
     *
     * @return Generator<int, array{
     *     row_number: int,
     *     data: array<string, mixed>
     * }>
     */
    public function read(string $filePath): Generator;

    /**
     * Determine whether this reader supports the supplied file.
     */
    public function supports(string $filePath): bool;
}

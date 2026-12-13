<?php

namespace App\Modules\Import\Services;

use App\Models\ImportBatch;
use App\Modules\Import\Readers\CsvImportReader;
use App\Modules\Import\Readers\ImportFileReaderInterface;
use App\Modules\Import\Readers\XlsxImportReader;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class ImportValidationService
{
    public function __construct(
        protected CsvImportReader $csvReader,
        protected XlsxImportReader $xlsxReader
    ) {
    }

    /**
     * Validate the file structure and determine its reader.
     */
    public function validateFile(
        ImportBatch $batch
    ): ImportFileReaderInterface {
        $batch->loadMissing('upload');

        $upload = $batch->upload;

        if (!$upload) {
            throw new RuntimeException(
                'The import batch has no associated upload.'
            );
        }

        if ($upload->status !== 'COMPLETED') {
            throw new RuntimeException(
                'The uploaded file has not been assembled successfully.'
            );
        }

        if (!$upload->file_path || !$upload->disk) {
            throw new RuntimeException(
                'The assembled file path is missing.'
            );
        }

        $disk = Storage::disk($upload->disk);

        if (!$disk->exists($upload->file_path)) {
            throw new RuntimeException(
                'The assembled import file could not be found.'
            );
        }

        $absolutePath = $disk->path($upload->file_path);

        if (!is_file($absolutePath) || !is_readable($absolutePath)) {
            throw new RuntimeException(
                'The assembled import file cannot be read.'
            );
        }

        if ($this->csvReader->supports($absolutePath)) {
            return $this->csvReader;
        }

        if ($this->xlsxReader->supports($absolutePath)) {
            return $this->xlsxReader;
        }

        $extension = strtolower(
            pathinfo($upload->original_name, PATHINFO_EXTENSION)
        );

        throw new RuntimeException(
            "Unsupported import file format: {$extension}. Only CSV and XLSX are supported."
        );
    }

    /**
     * Validate the required columns for an import type.
     */
    public function validateHeaders(
        ImportBatch $batch,
        array $headers
    ): void {
        $requiredHeaders = match ($batch->import_type) {
            'MASTER' => [
                'tin',
                'business_name',
                'phone_number',
            ],

            'PAID' => [
                'tin',
            ],

            default => throw new RuntimeException(
                'Unsupported import type.'
            ),
        };

        $missingHeaders = array_values(
            array_diff($requiredHeaders, $headers)
        );

        if (!empty($missingHeaders)) {
            throw new RuntimeException(
                'Missing required columns: ' .
                implode(', ', $missingHeaders)
            );
        }
    }

    /**
     * Normalize and validate one import row.
     *
     * Supported name columns:
     * first_name, middle_name, last_name
     *
     * Supported location columns:
     * city, subcity, wereda
     *
     * Database name column:
     * owner_name
     *
     * Location fields are optional.
     *
     * @return array{
     *     data: array<string, mixed>,
     *     errors: array<string, string[]>
     * }
     */
    public function validateRow(
        ImportBatch $batch,
        array $row
    ): array {
        $errors = [];

        /*
         * Build one owner name from the three Excel columns.
         *
         * If the Excel file contains separate name columns,
         * they take precedence over a combined owner_name.
         */
        $ownerName = $this->buildOwnerName($row);

        /*
         * Normalize all supported import fields.
         */
        $data = [
            'tin' => $this->normalizeTin(
                $row['tin'] ?? null
            ),

            'business_name' => $this->normalizeText(
                $row['business_name'] ?? null
            ),

            'owner_name' => $ownerName,

            'phone_number' => $this->normalizePhone(
                $row['phone_number'] ?? null
            ),

            // Optional trader location fields.
            'city' => $this->normalizeText(
                $row['city'] ?? null
            ),

            'subcity' => $this->normalizeText(
                $row['subcity'] ?? null
            ),

            'wereda' => $this->normalizeText(
                $row['wereda'] ?? null
            ),
        ];

        /*
         * TIN validation.
         */
        if ($data['tin'] === null) {
            $errors['tin'][] = 'TIN is required.';
        } elseif (
            !preg_match('/^[A-Z0-9-]{3,50}$/', $data['tin'])
        ) {
            $errors['tin'][] =
                'TIN must contain 3–50 letters, numbers, or hyphens.';
        }

        /*
         * MASTER import validation.
         */
        if ($batch->import_type === 'MASTER') {
            if ($data['business_name'] === null) {
                $errors['business_name'][] =
                    'Business name is required.';
            } elseif (
                mb_strlen($data['business_name']) > 255
            ) {
                $errors['business_name'][] =
                    'Business name cannot exceed 255 characters.';
            }

            if (
                $data['owner_name'] !== null &&
                mb_strlen($data['owner_name']) > 255
            ) {
                $errors['owner_name'][] =
                    'Owner name cannot exceed 255 characters.';
            }

            if ($data['phone_number'] === null) {
                $errors['phone_number'][] =
                    'Phone number is required.';
            } elseif (
                !$this->isValidPhone($data['phone_number'])
            ) {
                $errors['phone_number'][] =
                    'Phone number format is invalid.';
            }

            /*
             * Validate optional location fields.
             */
            foreach ([
                'city',
                'subcity',
                'wereda',
            ] as $field) {
                if (
                    $data[$field] !== null &&
                    mb_strlen($data[$field]) > 255
                ) {
                    $errors[$field][] =
                        ucfirst($field) .
                        ' cannot exceed 255 characters.';
                }
            }
        }

        return [
            'data' => $data,
            'errors' => $errors,
        ];
    }

    /**
     * Combine first, middle, and last name into owner_name.
     */
    private function buildOwnerName(array $row): ?string
    {
        $firstName = $this->normalizeText(
            $row['first_name'] ?? null
        );

        $middleName = $this->normalizeText(
            $row['middle_name'] ?? null
        );

        $lastName = $this->normalizeText(
            $row['last_name'] ?? null
        );

        $separateNames = array_filter(
            [
                $firstName,
                $middleName,
                $lastName,
            ],
            fn ($name) => $name !== null
        );

        if (!empty($separateNames)) {
            return implode(' ', $separateNames);
        }

        /*
         * Support files that already contain a combined name.
         */
        return $this->normalizeText(
            $row['owner_name']
                ?? $row['owner_manager_name']
                ?? $row['manager_name']
                ?? $row['owner']
                ?? $row['manager']
                ?? null
        );
    }

    /**
     * Normalize TIN.
     *
     * TIN is always stored as uppercase text.
     * Never convert it to an integer.
     */
    private function normalizeTin(mixed $value): ?string
    {
        if (!is_scalar($value)) {
            return null;
        }

        $value = strtoupper(trim((string) $value));

        return $value === '' ? null : $value;
    }

    /**
     * Normalize optional text fields.
     */
    private function normalizeText(mixed $value): ?string
    {
        if (!is_scalar($value)) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    /**
     * Normalize Ethiopian mobile phone numbers.
     *
     * Accepted:
     * 0912345678
     * 912345678
     * +251912345678
     * 251912345678
     * 0712345678
     * 712345678
     *
     * Stored format:
     * 251912345678
     * 251712345678
     */
    private function normalizePhone(mixed $value): ?string
    {
        if (!is_scalar($value)) {
            return null;
        }

        $phone = preg_replace(
            '/[\s\-\(\)]/',
            '',
            trim((string) $value)
        );

        if ($phone === '') {
            return null;
        }

        if (str_starts_with($phone, '+')) {
            $phone = substr($phone, 1);
        }

        if (preg_match('/^0[97]\d{8}$/', $phone)) {
            return '251' . substr($phone, 1);
        }

        if (preg_match('/^[97]\d{8}$/', $phone)) {
            return '251' . $phone;
        }

        return $phone;
    }

    /**
     * Validate normalized Ethiopian mobile number.
     */
    private function isValidPhone(string $phone): bool
    {
        return preg_match('/^251[97]\d{8}$/', $phone) === 1;
    }
}

<?php

namespace App\Modules\Import\Services;

use App\Models\ImportBatch;
use App\Modules\Import\Readers\CsvImportReader;
use App\Modules\Import\Readers\ImportFileReaderInterface;
use App\Modules\Import\Readers\XlsxImportReader;
use App\Support\TinNormalizer;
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
     * Validate the assembled import file and determine its reader.
     *
     * The import pipeline requires a local filesystem disk because
     * CSV and XLSX readers operate on absolute file paths.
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

        if (
            !is_string($upload->file_path) ||
            trim($upload->file_path) === ''
        ) {
            throw new RuntimeException(
                'The assembled file path is missing.'
            );
        }

        if (
            !is_string($upload->disk) ||
            trim($upload->disk) === ''
        ) {
            throw new RuntimeException(
                'The assembled file storage disk is missing.'
            );
        }

        $disk = Storage::disk($upload->disk);

        if (!$disk->exists($upload->file_path)) {
            throw new RuntimeException(
                'The assembled import file could not be found.'
            );
        }

        if (!method_exists($disk, 'path')) {
            throw new RuntimeException(
                'The import reader requires a local filesystem disk.'
            );
        }

        $absolutePath = $disk->path($upload->file_path);

        if (
            !is_file($absolutePath) ||
            !is_readable($absolutePath)
        ) {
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
            pathinfo(
                $upload->original_name ?? $absolutePath,
                PATHINFO_EXTENSION
            )
        );

        throw new RuntimeException(
            "Unsupported import file format: {$extension}. "
            . 'Only CSV and XLSX are supported.'
        );
    }

    /**
     * Validate required headers for the import type.
     *
     * Duplicate canonical headers are rejected, including aliases.
     *
     * @param array<int, string> $headers
     */
    public function validateHeaders(
        ImportBatch $batch,
        array $headers
    ): void {
        $requiredHeaders = match ($batch->import_type) {
            'MASTER' => [
                'tin',
                'license_number',
                'business_name',
                'phone_number',
                'first_name',
                'middle_name',
                'last_name',
            ],

            'PAID',
            'UNPAID' => [
                'tin',
                'license_number',
            ],

            default => throw new RuntimeException(
                'Unsupported import type: '
                . $batch->import_type
            ),
        };

        $normalizedHeaders = [];

        foreach ($headers as $header) {
            if (!is_string($header) && !is_numeric($header)) {
                throw new RuntimeException(
                    'The import file contains an invalid column header.'
                );
            }

            $normalized = $this->normalizeHeaderName(
                (string) $header
            );

            if ($normalized === '') {
                continue;
            }

            $normalizedHeaders[] = $normalized;
        }

        if (empty($normalizedHeaders)) {
            throw new RuntimeException(
                'The import file does not contain usable column headers.'
            );
        }

        if (
            count($normalizedHeaders) !==
            count(array_unique($normalizedHeaders))
        ) {
            throw new RuntimeException(
                'The import file contains duplicate columns after '
                . 'header normalization. Remove duplicate columns '
                . 'before importing.'
            );
        }

        $missingHeaders = array_values(
            array_diff(
                $requiredHeaders,
                $normalizedHeaders
            )
        );

        if (!empty($missingHeaders)) {
            throw new RuntimeException(
                'Missing required columns: '
                . implode(', ', $missingHeaders)
            );
        }
    }

    /**
     * Normalize source column names into canonical field names.
     */
    public function normalizeHeaderName(string $header): string
    {
        $header = preg_replace(
            '/^\xEF\xBB\xBF/',
            '',
            $header
        );

        $header = mb_strtolower(trim($header), 'UTF-8');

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

        $header = trim($header, '_');

        $aliases = [
            // TIN
            'tin_number' => 'tin',
            'tin_no' => 'tin',
            'tin_num' => 'tin',
            'tax_id' => 'tin',
            'tax_number' => 'tin',
            'taxpayer_id' => 'tin',
            'taxpayer_identification_number' => 'tin',

            // License number
            'license_no' => 'license_number',
            'license_num' => 'license_number',
            'licence_number' => 'license_number',
            'licence_no' => 'license_number',
            'licence_num' => 'license_number',
            'business_license' => 'license_number',
            'business_licence' => 'license_number',
            'business_license_number' => 'license_number',
            'business_licence_number' => 'license_number',
            'trade_license_number' => 'license_number',
            'trade_licence_number' => 'license_number',

            // Business name
            'business' => 'business_name',
            'businessname' => 'business_name',
            'trade_name' => 'business_name',
            'trading_name' => 'business_name',
            'name_of_business' => 'business_name',

            // Phone
            'phone' => 'phone_number',
            'mobile' => 'phone_number',
            'mobile_no' => 'phone_number',
            'mobile_number' => 'phone_number',
            'telephone' => 'phone_number',
            'telephone_no' => 'phone_number',
            'telephone_number' => 'phone_number',
            'contact_number' => 'phone_number',

            // First name
            'firstname' => 'first_name',
            'fname' => 'first_name',
            'f_name' => 'first_name',

            // Middle name
            'middlename' => 'middle_name',
            'mname' => 'middle_name',
            'm_name' => 'middle_name',

            // Last name
            'lastname' => 'last_name',
            'lname' => 'last_name',
            'l_name' => 'last_name',

            // Location: city
            'town' => 'city',
            'town_name' => 'city',
            'city_name' => 'city',

            // Location: subcity
            'sub_city' => 'subcity',
            'sub_city_name' => 'subcity',
            'subcity_name' => 'subcity',

            // Location: wereda
            'woreda' => 'wereda',
            'woreda_number' => 'wereda',
            'wereda_number' => 'wereda',
            'woreda_no' => 'wereda',
            'wereda_no' => 'wereda',
            'woreda_name' => 'wereda',
            'wereda_name' => 'wereda',
        ];

        return $aliases[$header] ?? $header;
    }

    /**
     * Normalize and validate one import row.
     *
     * MASTER requires:
     * - TIN
     * - License number
     * - Business name
     * - Phone number
     * - First name
     * - Middle name
     * - Last name
     *
     * PAID and UNPAID require:
     * - TIN
     * - License number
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
        if (!in_array(
            $batch->import_type,
            ['MASTER', 'PAID', 'UNPAID'],
            true
        )) {
            throw new RuntimeException(
                'Unsupported import type: '
                . $batch->import_type
            );
        }

        $errors = [];

        $data = [
            'tin' => $this->normalizeTin(
                $row['tin'] ?? null
            ),

            'license_number' => $this->normalizeLicenseNumber(
                $row['license_number'] ?? null
            ),

            'business_name' => $this->normalizeText(
                $row['business_name'] ?? null
            ),

            'owner_name' => $this->buildOwnerName($row),

            'phone_number' => $this->normalizePhone(
                $row['phone_number'] ?? null
            ),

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
         * TIN validation applies to every import type.
         *
         * TinNormalizer:
         * - Pads 1–9 digit TINs to 10 digits.
         * - Preserves valid 10-digit TINs.
         * - Rejects letters, symbols, empty values and values
         *   longer than 10 digits.
         */
        if ($data['tin'] === null) {
            $errors['tin'][] =
                'TIN must contain 1–10 numeric digits.';
        } elseif (!preg_match('/^[0-9]{10}$/', $data['tin'])) {
            $errors['tin'][] =
                'TIN must contain exactly 10 digits.';
        }

        /*
         * License number validation applies to every import type.
         */
        if ($data['license_number'] === null) {
            $errors['license_number'][] =
                'License number is required.';
        } elseif (
            mb_strlen($data['license_number'], 'UTF-8') > 100
        ) {
            $errors['license_number'][] =
                'License number cannot exceed 100 characters.';
        }

        /*
         * MASTER-specific validation.
         */
        if ($batch->import_type === 'MASTER') {
            if ($data['business_name'] === null) {
                $errors['business_name'][] =
                    'Business name is required.';
            } elseif (
                mb_strlen($data['business_name'], 'UTF-8') > 255
            ) {
                $errors['business_name'][] =
                    'Business name cannot exceed 255 characters.';
            }

            /*
             * Owner name is generated from the three source fields.
             * All three source fields are required.
             */
            foreach ([
                'first_name' => 'First name',
                'middle_name' => 'Middle name',
                'last_name' => 'Last name',
            ] as $field => $label) {
                $value = $this->normalizeText(
                    $row[$field] ?? null
                );

                if ($value === null) {
                    $errors[$field][] =
                        "{$label} is required.";
                } elseif (
                    mb_strlen($value, 'UTF-8') > 255
                ) {
                    $errors[$field][] =
                        "{$label} cannot exceed 255 characters.";
                }
            }

            if ($data['owner_name'] !== null) {
                if (
                    mb_strlen($data['owner_name'], 'UTF-8') > 255
                ) {
                    $errors['owner_name'][] =
                        'Generated owner name cannot exceed 255 characters.';
                }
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

            foreach ([
                'city',
                'subcity',
                'wereda',
            ] as $field) {
                if (
                    $data[$field] !== null &&
                    mb_strlen($data[$field], 'UTF-8') > 255
                ) {
                    $errors[$field][] =
                        ucfirst($field)
                        . ' cannot exceed 255 characters.';
                }
            }
        }

        return [
            'data' => $data,
            'errors' => $errors,
        ];
    }

    /**
     * Generate owner_name from first, middle and last names.
     *
     * The source owner_name column is intentionally not used.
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

        $parts = array_values(array_filter(
            [
                $firstName,
                $middleName,
                $lastName,
            ],
            static fn ($name) => $name !== null
        ));

        if (empty($parts)) {
            return null;
        }

        return implode(' ', $parts);
    }

    /**
     * Normalize TIN using the shared TIN normalizer.
     *
     * Always returns a 10-digit string or null.
     */
    private function normalizeTin(mixed $value): ?string
    {
        return TinNormalizer::normalize($value);
    }

    /**
     * Normalize license number.
     *
     * Keep license numbers as strings to preserve alphanumeric
     * values and leading zeros supplied by the reader.
     */
    private function normalizeLicenseNumber(
        mixed $value
    ): ?string {
        if (!is_scalar($value)) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    /**
     * Normalize optional text.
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
     * Normalize trader contact phone numbers for storage.
     *
     * Removes formatting characters only.
     * Does not add a country code or remove leading zeros.
     */
    private function normalizePhone(mixed $value): ?string
    {
        if (!is_scalar($value)) {
            return null;
        }

        $phone = preg_replace(
            '/[\s\-()]/',
            '',
            trim((string) $value)
        );

        if ($phone === null || $phone === '') {
            return null;
        }

        return $phone;
    }

    /**
     * Validate trader contact phone number.
     *
     * Accepts 7–20 digits, optionally prefixed with +.
     *
     * This is import validation only.
     * OTP-specific validation remains separate.
     */
    private function isValidPhone(string $phone): bool
    {
        return preg_match('/^\+?[0-9]{7,20}$/', $phone) === 1;
    }
}

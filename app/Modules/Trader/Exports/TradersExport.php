<?php

namespace App\Modules\Trader\Exports;

use Andegna\DateTime as EthiopianDateTime;
use App\Models\Trader;
use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class TradersExport implements
    FromQuery,
    WithHeadings,
    WithMapping,
    WithColumnWidths,
    WithStyles,
    WithColumnFormatting
{
    /**
     * Sequential export row counter.
     */
    private int $rowNumber = 0;

    /**
     * Application timezone.
     */
    private const TIMEZONE = 'Africa/Addis_Ababa';

    /**
     * Initialize export filters.
     */
    public function __construct(
        private readonly array $filters = []
    ) {}

    /**
     * Build the trader export query.
     *
     * Exports master trader records only.
     *
     * Supports:
     * - Global search across trader information.
     * - Individual city, subcity and wereda filters.
     * - Minimum license count.
     * - Maximum license count.
     *
     * Uses database chunking through FromQuery.
     */
    public function query(): Builder
    {
        $query = Trader::query()
            ->select([
                'id',
                'tin',
                'business_name',
                'owner_name',
                'phone_number',
                'city',
                'subcity',
                'wereda',
                'license_count',
                'last_imported_at',
            ]);

        /*
        |--------------------------------------------------------------------------
        | Global Search
        |--------------------------------------------------------------------------
        */

        $search = trim($this->filters['search'] ?? '');

        if ($search !== '') {
            $query->where(function (Builder $builder) use ($search) {
                $builder
                    ->where('tin', 'ILIKE', "%{$search}%")
                    ->orWhere('business_name', 'ILIKE', "%{$search}%")
                    ->orWhere('owner_name', 'ILIKE', "%{$search}%")
                    ->orWhere('phone_number', 'ILIKE', "%{$search}%")
                    ->orWhere('city', 'ILIKE', "%{$search}%")
                    ->orWhere('subcity', 'ILIKE', "%{$search}%")
                    ->orWhere('wereda', 'ILIKE', "%{$search}%");
            });
        }

        /*
        |--------------------------------------------------------------------------
        | Location Filters
        |--------------------------------------------------------------------------
        |
        | Multiple location filters are combined using AND conditions.
        |
        */

        foreach (['city', 'subcity', 'wereda'] as $field) {
            $value = trim($this->filters[$field] ?? '');

            if ($value !== '') {
                $query->where(
                    $field,
                    'ILIKE',
                    "%{$value}%"
                );
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Minimum License Count
        |--------------------------------------------------------------------------
        */

        $minLicenseCount = $this->filters['min_license_count'] ?? null;

        if ($minLicenseCount !== null && $minLicenseCount !== '') {
            $query->where(
                'license_count',
                '>=',
                (int) $minLicenseCount
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Maximum License Count
        |--------------------------------------------------------------------------
        */

        $maxLicenseCount = $this->filters['max_license_count'] ?? null;

        if ($maxLicenseCount !== null && $maxLicenseCount !== '') {
            $query->where(
                'license_count',
                '<=',
                (int) $maxLicenseCount
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Stable Export Ordering
        |--------------------------------------------------------------------------
        */

        return $query
            ->orderBy('business_name')
            ->orderBy('id');
    }

    /**
     * Define export column headings.
     */
    public function headings(): array
    {
        return [
            'No.',
            'TIN',
            'Business Name',
            'Owner Name',
            'Phone Number',
            'City',
            'Subcity',
            'Wereda',
            'License Count',
            'Last Imported At (E.C.)',
        ];
    }

    /**
     * Convert Gregorian timestamp to Ethiopian calendar.
     *
     * Database timestamps remain Gregorian.
     * Conversion is only performed for export display.
     */
    private function formatEthiopianDate($date): ?string
    {
        if ($date === null) {
            return null;
        }

        $gregorianDate = $date->copy()
            ->timezone(self::TIMEZONE);

        $ethiopianDate = new EthiopianDateTime(
            $gregorianDate
        );

        return $ethiopianDate->format('Y-m-d H:i:s');
    }

    /**
     * Map trader records into export rows.
     */
    public function map($trader): array
    {
        return [
            ++$this->rowNumber,
            (string) $trader->tin,
            $trader->business_name,
            $trader->owner_name,
            (string) $trader->phone_number,
            $trader->city,
            $trader->subcity,
            (string) $trader->wereda,
            (int) $trader->license_count,
            $this->formatEthiopianDate($trader->last_imported_at),
        ];
    }

    /**
     * Format Excel columns.
     *
     * Identifier columns are stored as text.
     * License count is stored as a number.
     * Ethiopian date is stored as text to preserve its display.
     */
    public function columnFormats(): array
    {
        return [
            'B' => NumberFormat::FORMAT_TEXT,
            'E' => NumberFormat::FORMAT_TEXT,
            'H' => NumberFormat::FORMAT_TEXT,
            'I' => NumberFormat::FORMAT_NUMBER,
            'J' => NumberFormat::FORMAT_TEXT,
        ];
    }

    /**
     * Define readable Excel column widths.
     */
    public function columnWidths(): array
    {
        return [
            'A' => 10,
            'B' => 22,
            'C' => 38,
            'D' => 30,
            'E' => 22,
            'F' => 20,
            'G' => 22,
            'H' => 15,
            'I' => 16,
            'J' => 27,
        ];
    }

    /**
     * Apply professional Excel formatting.
     */
    public function styles(Worksheet $sheet): array
    {
        // Freeze the header row.
        $sheet->freezePane('A2');

        // Enable filtering.
        $sheet->setAutoFilter('A1:J1');

        // Vertically center exported cells.
        $sheet->getStyle('A:J')
            ->getAlignment()
            ->setVertical(Alignment::VERTICAL_CENTER);

        // Style the header row.
        $sheet->getStyle('A1:J1')->applyFromArray([
            'font' => [
                'bold' => true,
                'size' => 11,
                'color' => [
                    'rgb' => 'FFFFFF',
                ],
            ],

            'fill' => [
                'fillType' => Fill::FILL_SOLID,
                'startColor' => [
                    'rgb' => '123C30',
                ],
            ],

            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_CENTER,
                'vertical' => Alignment::VERTICAL_CENTER,
                'wrapText' => true,
            ],

            'borders' => [
                'bottom' => [
                    'borderStyle' => Border::BORDER_MEDIUM,
                    'color' => [
                        'rgb' => '087F5B',
                    ],
                ],
            ],
        ]);

        // Header height.
        $sheet->getRowDimension(1)->setRowHeight(28);

        // Center sequential numbers.
        $sheet->getStyle('A:A')
            ->getAlignment()
            ->setHorizontal(Alignment::HORIZONTAL_CENTER);

        // Center license counts.
        $sheet->getStyle('I:I')
            ->getAlignment()
            ->setHorizontal(Alignment::HORIZONTAL_CENTER);

        return [];
    }
}

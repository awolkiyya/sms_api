<?php

namespace App\Modules\Trader\Exports;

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
            'Last Imported At',
        ];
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
            $trader->last_imported_at?->format('Y-m-d H:i:s'),
        ];
    }

    /**
     * Format identifier columns as text in Excel.
     *
     * Prevents Excel from converting identifiers
     * into numeric values.
     */
    public function columnFormats(): array
    {
        return [
            'B' => NumberFormat::FORMAT_TEXT,
            'E' => NumberFormat::FORMAT_TEXT,
            'H' => NumberFormat::FORMAT_TEXT,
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
            'I' => 24,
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
        $sheet->setAutoFilter(
            'A1:I1'
        );

        // Vertically center exported cells.
        $sheet->getStyle('A:I')
            ->getAlignment()
            ->setVertical(Alignment::VERTICAL_CENTER);

        // Style the header row.
        $sheet->getStyle('A1:I1')->applyFromArray([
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

        return [];
    }
}

<?php

namespace App\Modules\Trader\Exports;

use App\Models\Trader;
use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithCustomStartCell;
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
     * Build trader export query.
     *
     * Exports master trader records only.
     * Supports global search across trader information
     * and registered business locations.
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

        return $query
            ->orderBy('business_name')
            ->orderBy('id');
    }

    /**
     * Define Excel column headings.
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
     * Map trader records into Excel rows.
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
     * Format identifier columns as text.
     *
     * This preserves leading zeros and prevents
     * Excel from converting identifiers into numbers.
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
        // Freeze column headings.
        $sheet->freezePane('A2');

        // Enable filtering on all exported columns.
        $sheet->setAutoFilter(
            'A1:' . $sheet->getHighestColumn() . '1'
        );

        // Vertically center all cells.
        $sheet->getStyle(
            'A:I'
        )->getAlignment()->setVertical(
            Alignment::VERTICAL_CENTER
        );

        // Professional header formatting.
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

        // Set header row height.
        $sheet->getRowDimension(1)->setRowHeight(28);

        // Center sequential number column.
        $sheet->getStyle('A:A')
            ->getAlignment()
            ->setHorizontal(Alignment::HORIZONTAL_CENTER);

        return [];
    }
}

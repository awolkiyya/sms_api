<?php

namespace App\Modules\Trader\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Trader\Exports\TradersExport;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class TraderExportController extends Controller
{
    /**
     * Export master trader records.
     */
    public function export(Request $request): BinaryFileResponse
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'format' => ['nullable', Rule::in(['xlsx', 'csv'])],
        ]);

        $format = $filters['format'] ?? 'xlsx';

        $extension = $format === 'csv' ? 'csv' : 'xlsx';

        $filename = 'adama-traders-' . now()->format('Y-m-d-His')
            . '.' . $extension;

        return Excel::download(
            new TradersExport($filters),
            $filename
        );
    }
}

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
     *
     * Supported query parameters:
     * - search: Global search
     * - city: Filter by city
     * - subcity: Filter by subcity
     * - wereda: Filter by wereda
     * - format: xlsx or csv
     *
     * Authentication is enforced by the route middleware.
     */
    public function export(Request $request): BinaryFileResponse
    {
        $filters = $request->validate([
            'search' => [
                'nullable',
                'string',
                'max:255',
            ],

            'city' => [
                'nullable',
                'string',
                'max:255',
            ],

            'subcity' => [
                'nullable',
                'string',
                'max:255',
            ],

            'wereda' => [
                'nullable',
                'string',
                'max:255',
            ],

            'format' => [
                'nullable',
                'string',
                Rule::in(['xlsx', 'csv']),
            ],
        ]);

        // Remove surrounding whitespace from search filters.
        foreach (['search', 'city', 'subcity', 'wereda'] as $field) {
            if (isset($filters[$field])) {
                $filters[$field] = trim($filters[$field]);

                if ($filters[$field] === '') {
                    unset($filters[$field]);
                }
            }
        }

        $format = $filters['format'] ?? 'xlsx';

        $extension = $format === 'csv' ? 'csv' : 'xlsx';

        $filename = 'adama-traders-'
            . now()->format('Y-m-d-His')
            . '.'
            . $extension;

        return Excel::download(
            new TradersExport($filters),
            $filename
        );
    }
}

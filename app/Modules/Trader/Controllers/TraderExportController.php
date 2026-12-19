<?php

namespace App\Modules\Trader\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Trader\Exports\TradersExport;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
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
     * - min_license_count: Minimum number of licenses
     * - max_license_count: Maximum number of licenses
     * - format: xlsx or csv
     *
     * Authentication is enforced by the route middleware.
     */
    public function export(Request $request): BinaryFileResponse
    {
        $filters = $request->validate([
            'search' => [
                'sometimes',
                'nullable',
                'string',
                'max:255',
            ],

            'city' => [
                'sometimes',
                'nullable',
                'string',
                'max:255',
            ],

            'subcity' => [
                'sometimes',
                'nullable',
                'string',
                'max:255',
            ],

            'wereda' => [
                'sometimes',
                'nullable',
                'string',
                'max:255',
            ],

            // License count range filters
            'min_license_count' => [
                'sometimes',
                'nullable',
                'integer',
                'min:0',
            ],

            'max_license_count' => [
                'sometimes',
                'nullable',
                'integer',
                'min:0',
            ],

            'format' => [
                'sometimes',
                'nullable',
                'string',
                Rule::in(['xlsx', 'csv']),
            ],
        ]);

        // Validate the license count range.
        validator($filters, [
            'max_license_count' => [
                'nullable',
                'integer',
                'min:0',
                function (
                    string $attribute,
                    mixed $value,
                    \Closure $fail
                ) use ($filters) {
                    $min = $filters['min_license_count'] ?? null;

                    if (
                        $value !== null &&
                        $min !== null &&
                        (int) $value < (int) $min
                    ) {
                        $fail(
                            'The maximum license count must be greater than or equal to the minimum license count.'
                        );
                    }
                },
            ],
        ])->validate();

        // Remove surrounding whitespace from text filters.
        foreach (
            ['search', 'city', 'subcity', 'wereda'] as $field
        ) {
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

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ImportRow extends Model
{
    protected $table = 'import_rows';

    protected $fillable = [
        'import_batch_id',
        'row_number',
        'tin',
        'license_number',
        'duplicate_of_row_number',
        'business_name',
        'owner_name',
        'phone_number',
        'raw_data',
        'validation_status',
        'validation_errors',
        'processing_status',
        'processing_error',
        'processed_at',
    ];

    protected function casts(): array
    {
        return [
            'row_number' => 'integer',
            'duplicate_of_row_number' => 'integer',
            'raw_data' => 'array',
            'validation_errors' => 'array',
            'processed_at' => 'datetime',
        ];
    }

    public function importBatch(): BelongsTo
    {
        return $this->belongsTo(
            ImportBatch::class,
            'import_batch_id',
            'id'
        );
    }
}

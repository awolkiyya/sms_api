<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ImportRow extends Model
{
    protected $table = 'import_rows';

    protected $primaryKey = 'id';

    public $incrementing = true;

    protected $keyType = 'int';

    /*
    |--------------------------------------------------------------------------
    | Mass Assignment
    |--------------------------------------------------------------------------
    */

    protected $fillable = [
        'import_batch_id',
        'row_number',
        'tin',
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

    /*
    |--------------------------------------------------------------------------
    | Attribute Casting
    |--------------------------------------------------------------------------
    */

    protected function casts(): array
    {
        return [
            'row_number' => 'integer',

            'raw_data' => 'array',
            'validation_errors' => 'array',

            'processed_at' => 'datetime',
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Relationships
    |--------------------------------------------------------------------------
    */

    /**
     * Import batch to which this row belongs.
     */
    public function importBatch(): BelongsTo
    {
        return $this->belongsTo(
            ImportBatch::class,
            'import_batch_id',
            'id'
        );
    }
}

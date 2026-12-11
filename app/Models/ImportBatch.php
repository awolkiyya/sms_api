<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ImportBatch extends Model
{
    use HasUuids;

    protected $table = 'import_batches';

    protected $primaryKey = 'id';

    public $incrementing = false;

    protected $keyType = 'string';

    /*
    |--------------------------------------------------------------------------
    | Mass Assignment
    |--------------------------------------------------------------------------
    */

    protected $fillable = [
        'batch_number',
        'upload_id',
        'annual_period_id',
        'import_type',
        'import_mode',
        'status',
        'total_rows',
        'valid_rows',
        'invalid_rows',
        'processed_rows',
        'successful_rows',
        'failed_rows',
        'skipped_rows',
        'metadata',
        'error_message',
        'imported_by',
        'verified_at',
        'verified_by',
        'started_at',
        'completed_at',
        'failed_at',
    ];

    /*
    |--------------------------------------------------------------------------
    | Attribute Casting
    |--------------------------------------------------------------------------
    */

    protected function casts(): array
    {
        return [
            'total_rows' => 'integer',
            'valid_rows' => 'integer',
            'invalid_rows' => 'integer',
            'processed_rows' => 'integer',
            'successful_rows' => 'integer',
            'failed_rows' => 'integer',
            'skipped_rows' => 'integer',

            'metadata' => 'array',

            'verified_at' => 'datetime',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'failed_at' => 'datetime',
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Relationships
    |--------------------------------------------------------------------------
    */

    /**
     * Original upload associated with this batch.
     */
    public function upload(): BelongsTo
    {
        return $this->belongsTo(
            ImportUpload::class,
            'upload_id',
            'id'
        );
    }

    /**
     * Annual period associated with this batch.
     */
    public function annualPeriod(): BelongsTo
    {
        return $this->belongsTo(
            AnnualPeriod::class,
            'annual_period_id',
            'id'
        );
    }

    /**
     * User who uploaded and initiated the import.
     */
    public function importedBy(): BelongsTo
    {
        return $this->belongsTo(
            User::class,
            'imported_by',
            'id'
        );
    }

    /**
     * Backward-compatible alias for importedBy().
     */
    public function importer(): BelongsTo
    {
        return $this->importedBy();
    }

    /**
     * User who verified the import.
     */
    public function verifiedBy(): BelongsTo
    {
        return $this->belongsTo(
            User::class,
            'verified_by',
            'id'
        );
    }

    /**
     * Backward-compatible alias for verifiedBy().
     */
    public function verifier(): BelongsTo
    {
        return $this->verifiedBy();
    }

    /**
     * Rows staged from the imported file.
     *
     * The foreign key is import_batch_id,
     * as defined in the import_rows migration.
     */
    public function rows(): HasMany
    {
        return $this->hasMany(
            ImportRow::class,
            'import_batch_id',
            'id'
        );
    }
}

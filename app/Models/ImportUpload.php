<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class ImportUpload extends Model
{
    use HasUuids;

    protected $table = 'import_uploads';

    protected $primaryKey = 'id';

    public $incrementing = false;

    protected $keyType = 'string';

    /*
    |--------------------------------------------------------------------------
    | Mass Assignment
    |--------------------------------------------------------------------------
    */

    protected $fillable = [
        'original_name',
        'disk',
        'file_path',
        'mime_type',
        'file_size',
        'checksum',
        'chunk_size',
        'total_chunks',
        'status',
        'error_message',
        'metadata',
        'expires_at',
        'completed_at',
        'uploaded_by',
    ];

    /*
    |--------------------------------------------------------------------------
    | Attribute Casting
    |--------------------------------------------------------------------------
    */

    protected function casts(): array
    {
        return [
            'file_size' => 'integer',
            'chunk_size' => 'integer',
            'total_chunks' => 'integer',

            'metadata' => 'array',

            'expires_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Relationships
    |--------------------------------------------------------------------------
    */

    /**
     * User who initialized the upload.
     */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(
            User::class,
            'uploaded_by',
            'id'
        );
    }

    /**
     * Chunks belonging to this upload.
     */
    public function chunks(): HasMany
    {
        return $this->hasMany(
            ImportUploadChunk::class,
            'upload_id',
            'id'
        );
    }

    /**
     * Import batch created from this upload.
     */
    public function importBatch(): HasOne
    {
        return $this->hasOne(
            ImportBatch::class,
            'upload_id',
            'id'
        );
    }
}

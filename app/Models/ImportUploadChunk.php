<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ImportUploadChunk extends Model
{
    use HasUuids;

    protected $table = 'import_upload_chunks';

    protected $primaryKey = 'id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'upload_id',
        'chunk_index',
        'file_path',
        'file_size',
        'checksum',
        'uploaded_at',
    ];

    protected function casts(): array
    {
        return [
            'chunk_index' => 'integer',
            'file_size' => 'integer',
            'uploaded_at' => 'datetime',
        ];
    }

    public function upload(): BelongsTo
    {
        return $this->belongsTo(
            ImportUpload::class,
            'upload_id'
        );
    }
}
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class RecordNote extends Model
{
    protected $guarded = ['id'];

    public function notable(): MorphTo { return $this->morphTo(); }
    public function user(): BelongsTo { return $this->belongsTo(User::class); }
    public function mentions(): HasMany { return $this->hasMany(RecordNoteMention::class); }

    public function isImage(): bool
    {
        return (bool) $this->file_name && (bool) preg_match('/\.(png|jpe?g|gif|webp)$/i', $this->file_name);
    }
}

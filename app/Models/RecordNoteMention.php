<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RecordNoteMention extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['read_at' => 'datetime'];

    public function note(): BelongsTo { return $this->belongsTo(RecordNote::class, 'record_note_id'); }
    public function user(): BelongsTo { return $this->belongsTo(User::class); }
}

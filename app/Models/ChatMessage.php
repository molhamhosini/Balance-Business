<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ChatMessage extends Model
{
    protected $guarded = ['id'];

    public function conversation(): BelongsTo { return $this->belongsTo(ChatConversation::class, 'conversation_id'); }
    public function user(): BelongsTo { return $this->belongsTo(User::class); }

    public function isImage(): bool
    {
        return (bool) $this->file_name && (bool) preg_match('/\.(png|jpe?g|gif|webp)$/i', $this->file_name);
    }
}

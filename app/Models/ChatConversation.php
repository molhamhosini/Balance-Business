<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ChatConversation extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['last_message_at' => 'datetime'];

    public function company(): BelongsTo { return $this->belongsTo(Company::class); }
    public function userA(): BelongsTo { return $this->belongsTo(User::class, 'user_a_id'); }
    public function userB(): BelongsTo { return $this->belongsTo(User::class, 'user_b_id'); }
    public function messages(): HasMany { return $this->hasMany(ChatMessage::class, 'conversation_id'); }
    public function reads(): HasMany { return $this->hasMany(ChatRead::class, 'conversation_id'); }

    /** The other person of a private conversation. */
    public function other(User $me): ?User
    {
        return $this->type === 'direct' ? ($this->user_a_id === $me->id ? $this->userB : $this->userA) : null;
    }
}

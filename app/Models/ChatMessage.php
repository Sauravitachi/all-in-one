<?php

namespace App\Models;

use App\Traits\Models\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ChatMessage extends Model
{
    use BelongsToCompany;
    protected $fillable = [
        'chat_session_id',
        'role',
        'message',
        'action_link',
        'action_label',
    ];

    public function session(): BelongsTo
    {
        return $this->belongsTo(ChatSession::class);
    }
}

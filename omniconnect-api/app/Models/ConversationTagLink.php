<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * A tag on a conversation (conversation_tag pivot). Has its own UUID so the
 * /conversation-tags resource can address single links.
 */
class ConversationTagLink extends Pivot
{
    use HasUuids;

    protected $table = 'conversation_tag';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = true;

    protected $guarded = [];

    public function tag()
    {
        return $this->belongsTo(Tag::class);
    }

    public function conversation()
    {
        return $this->belongsTo(Conversation::class);
    }
}

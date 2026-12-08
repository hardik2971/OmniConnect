<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A directed connection between two bot nodes; `condition_value` names the branch it serves. */
class BotEdge extends TenantModel
{
    protected function casts(): array
    {
        return ['sort_order' => 'integer'];
    }

    public function flow(): BelongsTo
    {
        return $this->belongsTo(BotFlow::class, 'flow_id');
    }

    public function sourceNode(): BelongsTo
    {
        return $this->belongsTo(BotNode::class, 'source_node_id');
    }

    public function targetNode(): BelongsTo
    {
        return $this->belongsTo(BotNode::class, 'target_node_id');
    }
}

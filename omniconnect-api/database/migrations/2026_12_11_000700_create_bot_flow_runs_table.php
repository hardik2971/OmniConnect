<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * One row per chatbot run. conversation_bot_sessions keeps only the latest run of each chat, so
 * counting from it lost every earlier run.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bot_flow_runs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('flow_id')->constrained('bot_flows')->cascadeOnDelete();
            $table->foreignUuid('conversation_id')->constrained('conversations')->cascadeOnDelete();
            // running | completed | handed_off | expired | error | replaced
            $table->string('status', 16)->default('running');
            $table->unsignedInteger('step_count')->default(0);
            $table->timestamp('started_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->timestamps();
            $table->index(['flow_id', 'started_at']);
            $table->index(['conversation_id', 'ended_at']);
        });

        DB::table('conversation_bot_sessions')->orderBy('id')->chunk(500, function ($sessions) {
            DB::table('bot_flow_runs')->insert($sessions->map(fn ($s) => [
                'id' => (string) Str::uuid7(), 'business_id' => $s->business_id, 'flow_id' => $s->flow_id, 'conversation_id' => $s->conversation_id,
                'status' => in_array($s->status, ['active', 'waiting'], true) ? 'running' : $s->status,
                'step_count' => $s->step_count, 'started_at' => $s->started_at ?? $s->created_at,
                'ended_at' => in_array($s->status, ['active', 'waiting'], true) ? null : ($s->completed_at ?? $s->handed_off_at ?? $s->updated_at),
                'created_at' => $s->created_at, 'updated_at' => $s->updated_at,
            ])->all());
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bot_flow_runs');
    }
};

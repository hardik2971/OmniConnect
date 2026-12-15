<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/** Leads from click-to-WhatsApp ads, WhatsApp form answers, auto-replying canned responses and why a call ended. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ad_leads', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('contact_id')->constrained('contacts')->cascadeOnDelete();
            $table->foreignUuid('conversation_id')->nullable()->constrained('conversations')->nullOnDelete();
            $table->uuid('message_id')->unique();
            $table->string('source_type', 16)->default('ad'); // ad | post
            $table->string('source_id', 64)->nullable(); // Meta ad or post id
            $table->text('source_url')->nullable();
            $table->string('headline')->nullable();
            $table->text('body')->nullable();
            $table->string('media_type', 16)->nullable();
            $table->text('media_url')->nullable();
            $table->string('ctwa_clid')->nullable();
            $table->timestamp('referred_at')->nullable();
            $table->timestamps();
            $table->index(['business_id', 'referred_at']);
            $table->index(['business_id', 'source_id']);
        });

        Schema::create('whatsapp_flow_submissions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('whatsapp_flow_id')->nullable()->constrained('whatsapp_flows')->cascadeOnDelete();
            $table->foreignUuid('contact_id')->constrained('contacts')->cascadeOnDelete();
            $table->foreignUuid('conversation_id')->nullable()->constrained('conversations')->nullOnDelete();
            $table->uuid('message_id')->unique();
            $table->json('answers');
            $table->boolean('is_test')->default(false);
            $table->timestamp('submitted_at')->nullable();
            $table->timestamps();
            $table->index(['whatsapp_flow_id', 'submitted_at']);
        });

        Schema::table('canned_responses', function (Blueprint $table) {
            $table->json('trigger_keywords')->nullable();
            $table->string('match_type', 16)->default('contains'); // contains | exact | fuzzy
            $table->boolean('auto_reply')->default(false);
            $table->boolean('is_active')->default(true);
        });

        Schema::table('calls', function (Blueprint $table) {
            $table->string('end_reason', 32)->nullable();
        });

        $this->pastLeads();
    }

    /** Messages have always kept the ad they came from, so leads from before this release are listed too. */
    private function pastLeads(): void
    {
        DB::table('messages')->join('conversations', 'conversations.id', '=', 'messages.conversation_id')
            ->where('messages.direction', 'inbound')->whereNotNull('messages.payload->referral')
            ->select('messages.id', 'messages.business_id', 'messages.conversation_id', 'messages.payload', 'messages.created_at', 'conversations.contact_id')
            ->chunkById(500, function ($rows) {
                $leads = [];
                foreach ($rows as $m) {
                    $r = json_decode((string) $m->payload, true)['referral'] ?? null;
                    if (! is_array($r) || ! $m->contact_id) {
                        continue;
                    }
                    $text = fn (string $key, int $max) => is_scalar($r[$key] ?? null) ? mb_substr((string) $r[$key], 0, $max) : null;
                    $url = fn (string $key) => ($u = $text($key, 2048)) && preg_match('#^https?://#i', $u) ? $u : null;
                    $leads[] = [
                        'id' => (string) Str::uuid(), 'business_id' => $m->business_id, 'contact_id' => $m->contact_id,
                        'conversation_id' => $m->conversation_id, 'message_id' => $m->id,
                        'source_type' => ($r['source_type'] ?? 'ad') === 'post' ? 'post' : 'ad',
                        'source_id' => $text('source_id', 64), 'source_url' => $url('source_url'), 'headline' => $text('headline', 255),
                        'body' => $text('body', 2000), 'media_type' => $text('media_type', 16),
                        'media_url' => $url('image_url') ?? $url('video_url') ?? $url('thumbnail_url'), 'ctwa_clid' => $text('ctwa_clid', 255),
                        'referred_at' => $m->created_at, 'created_at' => now(), 'updated_at' => now(),
                    ];
                }
                DB::table('ad_leads')->insert($leads);
            }, 'messages.id', 'id');
    }

    public function down(): void
    {
        Schema::table('calls', fn (Blueprint $table) => $table->dropColumn('end_reason'));
        Schema::table('canned_responses', fn (Blueprint $table) => $table->dropColumn(['trigger_keywords', 'match_type', 'auto_reply', 'is_active']));
        Schema::dropIfExists('whatsapp_flow_submissions');
        Schema::dropIfExists('ad_leads');
    }
};

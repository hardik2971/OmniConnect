<?php

use App\Http\Controllers\Api\V1\PublicApi\PublicAnalyticsController as Analytics;
use App\Http\Controllers\Api\V1\PublicApi\PublicCampaignController as Campaigns;
use App\Http\Controllers\Api\V1\PublicApi\PublicContactController as Contacts;
use App\Http\Controllers\Api\V1\PublicApi\PublicConversationController as Conversations;
use App\Http\Controllers\Api\V1\PublicApi\PublicMediaController as Media;
use App\Http\Controllers\Api\V1\PublicApi\PublicMessageController as Messages;
use App\Http\Controllers\Api\V1\PublicApi\PublicMetaController as Meta;
use App\Http\Controllers\Api\V1\PublicApi\PublicOperatorController as Operators;
use App\Http\Controllers\Api\V1\PublicApi\PublicTemplateController as Templates;
use App\Http\Middleware\AuthenticateConnectorToken;
use App\Http\Middleware\EnforceConnectorApiLimits;
use App\Http\Middleware\RequireConnectorScope;
use App\Services\Connectors\ConnectorScopes as S;
use Illuminate\Support\Facades\Route;

/*
| Public connector API — authenticated by connector API tokens (not Sanctum).
| Order per route: token auth (+ audit log / usage) → scope → monthly quota + rate limit → controller.
*/
$scoped = fn (string $scope) => [RequireConnectorScope::class.':'.$scope, EnforceConnectorApiLimits::class];

Route::prefix('public')->group(function () use ($scoped) {
    Route::get('openapi.json', [Meta::class, 'openapi']);

    Route::middleware(AuthenticateConnectorToken::class)->group(function () use ($scoped) {
        Route::get('connector-test', [Meta::class, 'connectorTest'])->middleware($scoped(S::CONTACTS_READ));

        Route::get('contacts', [Contacts::class, 'index'])->middleware($scoped(S::CONTACTS_READ));
        Route::get('contacts/{id}', [Contacts::class, 'show'])->middleware($scoped(S::CONTACTS_READ))->whereUuid('id');
        Route::post('contacts', [Contacts::class, 'store'])->middleware($scoped(S::CONTACTS_WRITE));
        Route::patch('contacts/{id}', [Contacts::class, 'update'])->middleware($scoped(S::CONTACTS_WRITE))->whereUuid('id');
        Route::delete('contacts/{id}', [Contacts::class, 'destroy'])->middleware($scoped(S::CONTACTS_WRITE))->whereUuid('id');

        Route::get('message-templates', [Templates::class, 'index'])->middleware($scoped(S::TEMPLATES_READ));
        Route::get('message-templates/{id}', [Templates::class, 'show'])->middleware($scoped(S::TEMPLATES_READ))->whereUuid('id');

        Route::get('conversations', [Conversations::class, 'index'])->middleware($scoped(S::CONVERSATIONS_READ));
        Route::get('conversations/{id}', [Conversations::class, 'show'])->middleware($scoped(S::CONVERSATIONS_READ))->whereUuid('id');
        Route::get('conversations/{id}/transcript', [Conversations::class, 'transcript'])->middleware($scoped(S::CONVERSATIONS_READ))->whereUuid('id');
        Route::patch('conversations/{id}', [Conversations::class, 'update'])->middleware($scoped(S::CONVERSATIONS_WRITE))->whereUuid('id');
        Route::post('conversations/{id}/read', [Conversations::class, 'markRead'])->middleware($scoped(S::CONVERSATIONS_WRITE))->whereUuid('id');
        Route::post('conversations/{id}/pin', [Conversations::class, 'pin'])->middleware($scoped(S::CONVERSATIONS_WRITE))->whereUuid('id');
        Route::post('conversations/{id}/unpin', [Conversations::class, 'unpin'])->middleware($scoped(S::CONVERSATIONS_WRITE))->whereUuid('id');
        Route::post('conversations/{id}/assign', [Conversations::class, 'assign'])->middleware($scoped(S::CONVERSATIONS_ASSIGN))->whereUuid('id');

        Route::get('messages', [Messages::class, 'index'])->middleware($scoped(S::MESSAGES_READ));
        Route::get('messages/{messageId}/media', [Messages::class, 'media'])->middleware($scoped(S::MEDIA_READ))->whereUuid('messageId');
        Route::post('messages/send', [Messages::class, 'send'])->middleware($scoped(S::MESSAGES_SEND));
        Route::post('media', [Media::class, 'store'])->middleware($scoped(S::MEDIA_WRITE));

        Route::get('operators', [Operators::class, 'operators'])->middleware($scoped(S::OPERATORS_READ));
        Route::get('teams', [Operators::class, 'teams'])->middleware($scoped(S::OPERATORS_READ));

        Route::get('campaigns', [Campaigns::class, 'index'])->middleware($scoped(S::CAMPAIGNS_READ));
        Route::post('campaigns', [Campaigns::class, 'store'])->middleware($scoped(S::CAMPAIGNS_WRITE));
        Route::get('campaigns/overview/limits', [Campaigns::class, 'limits'])->middleware($scoped(S::CAMPAIGNS_READ));
        Route::get('campaigns/overview/stats', [Campaigns::class, 'stats'])->middleware($scoped(S::CAMPAIGNS_READ));
        Route::get('campaigns/{id}', [Campaigns::class, 'show'])->middleware($scoped(S::CAMPAIGNS_READ))->whereUuid('id');
        Route::post('campaigns/{id}/send-now', [Campaigns::class, 'sendNow'])->middleware($scoped(S::CAMPAIGNS_SEND))->whereUuid('id');
        Route::post('campaigns/{id}/schedule', [Campaigns::class, 'schedule'])->middleware($scoped(S::CAMPAIGNS_SEND))->whereUuid('id');

        Route::prefix('analytics')->group(function () use ($scoped) {
            Route::get('inbox/filters', [Analytics::class, 'inboxFilters'])->middleware($scoped(S::ANALYTICS_READ));
            Route::get('inbox/overview', [Analytics::class, 'inboxOverview'])->middleware($scoped(S::ANALYTICS_READ));
            Route::get('inbox/charts', [Analytics::class, 'inboxCharts'])->middleware($scoped(S::ANALYTICS_READ));
            Route::get('inbox/messages', [Analytics::class, 'inboxMessages'])->middleware($scoped(S::ANALYTICS_READ));
            Route::get('inbox/operator-performance', [Analytics::class, 'inboxOperatorPerformance'])->middleware($scoped(S::ANALYTICS_READ));
            Route::get('whatsapp-calls/filters', [Analytics::class, 'callsFilters'])->middleware($scoped(S::ANALYTICS_READ));
            Route::get('whatsapp-calls/overview', [Analytics::class, 'callsOverview'])->middleware($scoped(S::ANALYTICS_READ));
            Route::get('whatsapp-calls/charts', [Analytics::class, 'callsCharts'])->middleware($scoped(S::ANALYTICS_READ));
            Route::get('whatsapp-calls/agent-performance', [Analytics::class, 'callsAgentPerformance'])->middleware($scoped(S::ANALYTICS_READ));
        });
    });
});

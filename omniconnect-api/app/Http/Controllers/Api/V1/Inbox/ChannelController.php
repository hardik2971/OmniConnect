<?php

namespace App\Http\Controllers\Api\V1\Inbox;

use App\Http\Controllers\Controller;
use App\Models\ChannelConnection;
use App\Services\Channels\ChannelConnectionService;
use App\Services\Channels\Channels;
use App\Services\Connectors\ConnectorException;
use App\Services\Connectors\MetaPagesService;
use App\Services\Email\EmailAccount;
use App\Services\Subscriptions\EntitlementService;
use App\Support\ApiResponse;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** /channels: the places customers can write from. */
class ChannelController extends Controller
{
    public function __construct(private ChannelConnectionService $channels) {}

    public function index(): JsonResponse
    {
        return ApiResponse::success($this->channels->overview());
    }

    public function store(Request $request, MetaPagesService $pages): JsonResponse
    {
        // The plan decides which kinds of channel can be connected (and how many: see connect()).
        $type = $request->input('type');
        if (is_string($type) && array_key_exists($type, Channels::DRIVERS)) {
            app(EntitlementService::class)->enforceFeature(Tenant::idOrFail(), 'channel:'.$type);
        }
        $data = $request->validate([
            'type' => ['required', Rule::in(array_keys(Channels::DRIVERS))],
            'name' => 'nullable|string|max:100',
            'bot_token' => 'required_if:type,telegram|nullable|string|max:200',
            'account_sid' => 'required_if:type,sms|nullable|string|max:64',
            'auth_token' => 'required_if:type,sms|nullable|string|max:128',
            'phone_number' => 'required_if:type,sms|nullable|string|max:32',
            'page_id' => 'required_if:type,messenger,instagram|nullable|string|max:64',
        ] + EmailAccount::rules(true));
        if (! $this->channels->isAvailable($data['type'])) {
            return ApiResponse::error('Facebook is not set up on the server yet.', 501);
        }
        try {
            if (! empty($data['page_id'])) {
                $data['access_token'] = $pages->find($data['page_id'])['access_token'];
            }
        } catch (ConnectorException $e) {
            return ApiResponse::error($e->getMessage(), $e->status);
        }

        return ApiResponse::created($this->channels->format($this->channels->connect($data['type'], $data, $request->user())), 'Channel connected');
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $c = ChannelConnection::where('status', ChannelConnection::CONNECTED)->findOrFail($id);
        $data = $request->validate([
            'name' => 'sometimes|required|string|max:100',
            'is_enabled' => 'sometimes|boolean',
            'bot_token' => 'nullable|string|max:200',
            'account_sid' => 'nullable|string|max:64',
            'auth_token' => 'nullable|string|max:128',
        ] + EmailAccount::rules(false));
        $data = EmailAccount::stringPorts($data); // only text fields replace saved keys

        return ApiResponse::success($this->channels->format($this->channels->update($c, $data)), 'Saved');
    }

    /** PATCH /channels/whatsapp: switches the main WhatsApp number on or off (administrators). */
    public function whatsapp(Request $request): JsonResponse
    {
        $data = $request->validate(['is_enabled' => 'required|boolean']);
        $whatsapp = $this->channels->setWhatsappEnabled((bool) $data['is_enabled']);

        return ApiResponse::success($whatsapp, $whatsapp['is_enabled'] ? 'WhatsApp switched on' : 'WhatsApp switched off');
    }

    public function destroy(string $id): JsonResponse
    {
        $this->channels->disconnect(ChannelConnection::where('status', ChannelConnection::CONNECTED)->findOrFail($id));

        return ApiResponse::success(null, 'Channel disconnected');
    }
}

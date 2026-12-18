<?php

namespace App\Services\Ads;

use App\Exceptions\WhatsAppException;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

/**
 * Meta refused one part of a new campaign. Says which part (campaign, ad set or ad, by its place in the request) and
 * whether what was made before it was removed again.
 */
class AdBuildException extends WhatsAppException
{
    /**
     * @param  array{path: string, object: string, name: ?string, message: string}  $failed
     * @param  ?string  $leftover  a switched-off campaign that could not be removed
     */
    public function __construct(WhatsAppException $e, public array $failed, public bool $cleanedUp, public ?string $leftover = null)
    {
        parent::__construct($e->getMessage(), $e->metaCode, $e->status, $e->metaSubcode, $e->error);
    }

    public function render(): JsonResponse
    {
        $what = match ($this->failed['object']) {
            'campaign' => 'The campaign',
            'ad_set' => 'Ad set “'.$this->failed['name'].'”',
            'ad' => 'Ad “'.$this->failed['name'].'”',
            default => 'A picture or video of ad “'.$this->failed['name'].'”',
        };
        $after = $this->leftover
            ? ' A switched-off campaign was left in your ad account; delete it in Meta Ads Manager.'
            : ($this->cleanedUp ? ' Nothing was left in your ad account.' : '');

        return ApiResponse::error($what.': '.$this->getMessage().$after, $this->status, [
            'meta_code' => $this->metaCode, 'failed' => $this->failed, 'cleaned_up' => $this->cleanedUp, 'leftover_campaign_id' => $this->leftover,
            // The same, keyed by the place in the request, as validation errors are.
            'errors' => [$this->failed['path'] => [$this->failed['message']]],
        ]);
    }
}

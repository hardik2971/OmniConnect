<?php

namespace App\Http\Controllers\Api\V1\Commerce;

use App\Http\Controllers\Controller;
use App\Models\DiscountCode;
use App\Services\Commerce\CommerceConstants;
use App\Services\Commerce\DiscountService;
use App\Services\Shopify\ShopifyException;
use App\Services\WooCommerce\WooCommerceException;
use App\Support\ApiResponse;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Commerce → Discounts. A code's value never changes after it was made: customers may already have it. */
class DiscountCodeController extends Controller
{
    use Concerns;

    public function __construct(private DiscountService $discounts) {}

    /** ?state=active|ended, ?search= */
    public function index(Request $request): JsonResponse
    {
        $q = DiscountCode::query()->withCount('uses');
        $live = fn ($w) => $w->where('is_active', true)->where(fn ($e) => $e->whereNull('expires_at')->orWhere('expires_at', '>', now()));
        match ($request->query('state')) {
            'active' => $q->where($live),
            'ended' => $q->whereNot($live),
            default => null,
        };
        if (($search = trim((string) $request->query('search', ''))) !== '') {
            $q->where('code', 'like', '%'.addcslashes($search, '%_\\').'%');
        }

        return ApiResponse::paginated($q->latest()->paginate($this->perPage($request)));
    }

    public function store(Request $request): JsonResponse
    {
        $request->merge(['code' => DiscountService::normalize($request->input('code')) ?: null]);
        $data = $request->validate([
            'type' => ['required', Rule::in([DiscountCode::PERCENT, DiscountCode::FIXED])],
            'value' => ['required', 'numeric', 'min:0.01', 'decimal:0,2', $request->input('type') === DiscountCode::PERCENT ? 'max:100' : 'max:'.CommerceConstants::PRODUCT_PRICE_MAX],
            'code' => ['nullable', 'string', 'regex:'.DiscountService::CODE_PATTERN,
                Rule::unique('discount_codes', 'code')->where('business_id', Tenant::idOrFail()),
                fn ($a, $v, $fail) => DiscountService::isReserved((string) $v) ? $fail('Customers type this word for other reasons. Pick another code.') : null],
            'currency' => ['nullable', Rule::in(CommerceConstants::CURRENCIES)],
            'valid_days' => ['nullable', 'integer', 'min:1', 'max:730'],
            'expires_at' => ['nullable', 'date', 'after:now'],
            'min_order_amount' => ['nullable', 'numeric', 'min:0', 'max:'.CommerceConstants::PRODUCT_PRICE_MAX],
            'max_uses' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'once_per_customer' => ['nullable', 'boolean'],
        ], [
            'code.regex' => 'Use 4 to 32 letters, numbers or dashes.',
            'code.unique' => 'You already have this code.',
        ]);

        return ApiResponse::created($this->discounts->create($data, $request->user())->loadCount('uses'), 'Discount code created.');
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['is_active' => ['required', 'boolean']]);
        $code = $this->discounts->setActive(DiscountCode::findOrFail($id), $data['is_active']);

        return ApiResponse::success($code->loadCount('uses'), $data['is_active'] ? 'Code turned on.' : 'Code turned off.');
    }

    public function destroy(string $id): JsonResponse
    {
        try {
            $this->discounts->delete(DiscountCode::findOrFail($id));
        } catch (WooCommerceException $e) {
            return ApiResponse::error('The code is still in your WooCommerce store, so it was not deleted. '.$e->getMessage(), 409);
        } catch (ShopifyException $e) {
            return ApiResponse::error('The code is still in your Shopify store, so it was not deleted. '.$e->getMessage(), 409);
        }

        return ApiResponse::success(null, 'Deleted');
    }

    /** GET /discount-codes/check?code&subtotal&currency&contact_id — what a code takes off an order being typed in. */
    public function check(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:40'], 'subtotal' => ['required', 'numeric', 'min:0'],
            'currency' => ['nullable', 'string', 'max:8'], 'contact_id' => ['nullable', 'uuid'],
        ]);
        $code = DiscountCode::where('code', DiscountService::normalize($data['code']))->first();
        $problem = $code ? $this->discounts->problem($code, (float) $data['subtotal'], $data['currency'] ?? null, $data['contact_id'] ?? null) : 'There is no such code.';

        return ApiResponse::success([
            'valid' => ! $problem, 'error' => $problem,
            'amount' => $problem ? 0 : DiscountService::amount($code, (float) $data['subtotal']),
            'label' => $code?->label(),
        ]);
    }
}

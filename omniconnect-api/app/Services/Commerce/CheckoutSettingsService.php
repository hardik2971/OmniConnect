<?php

namespace App\Services\Commerce;

use App\Models\Business;
use App\Models\CatalogCheckoutSetting;
use App\Support\Tenant;

/** Catalog checkout settings (payment methods, auto-collect, address capture). Current Tenant context. */
class CheckoutSettingsService
{
    public function row(): ?CatalogCheckoutSetting
    {
        return CatalogCheckoutSetting::first();
    }

    public function get(): array
    {
        $row = $this->row();
        $out = CommerceConstants::CHECKOUT_SETTINGS_DEFAULTS;
        if (! $row) {
            $out['currency'] = $this->derivedCurrency();

            return $out;
        }
        foreach (array_keys($out) as $k) {
            $out[$k] = $row->{$k};
        }
        $out['cod_max_amount'] = $row->cod_max_amount === null ? null : (float) $row->cod_max_amount;
        $out['payment_link_expiry_hours'] = $row->payment_link_expiry_hours === null ? null : (int) $row->payment_link_expiry_hours;
        $out['address_capture_method'] = $row->address_capture_method ?: CommerceConstants::ADDRESS_WHATSAPP_FLOW;
        $out['online_collection_method'] = $row->online_collection_method ?: CommerceConstants::COLLECTION_PAYMENT_LINK;
        $out['online_payment_provider'] = $row->online_payment_provider ?: CommerceConstants::PROVIDER_RAZORPAY;
        $out['currency'] = $row->currency ?: $this->derivedCurrency();

        return $out;
    }

    /** The currency products and orders default to: the saved store currency, else derived from the business. */
    public function storeCurrency(): string
    {
        return (string) $this->get()['currency'];
    }

    private function derivedCurrency(): string
    {
        $id = Tenant::id();

        return CommerceConstants::currencyForBusiness($id ? Business::find($id) : null);
    }

    /** Upsert; at least one payment method always stays enabled. */
    public function update(array $patch): array
    {
        $next = $this->get();
        foreach (['online_enabled', 'cod_enabled', 'auto_send_payment_link', 'collect_address', 'cod_confirmation_required'] as $k) {
            if (array_key_exists($k, $patch) && is_bool($patch[$k])) {
                $next[$k] = $patch[$k];
            }
        }
        if (array_key_exists('address_capture_method', $patch)) {
            $m = (string) $patch['address_capture_method'];
            $next['address_capture_method'] = in_array($m, CommerceConstants::ADDRESS_METHODS, true) ? $m : CommerceConstants::ADDRESS_WHATSAPP_FLOW;
        }
        foreach (['address_flow_id', 'address_bot_flow_id'] as $k) {
            if (array_key_exists($k, $patch)) {
                $next[$k] = $patch[$k] ? (string) $patch[$k] : null;
            }
        }
        if (array_key_exists('cod_max_amount', $patch)) {
            $n = is_numeric($patch['cod_max_amount']) ? (float) $patch['cod_max_amount'] : 0;
            $next['cod_max_amount'] = $n > 0 ? $n : null;
        }
        if (array_key_exists('payment_link_expiry_hours', $patch)) {
            $n = is_numeric($patch['payment_link_expiry_hours']) ? (int) floor((float) $patch['payment_link_expiry_hours']) : 0;
            $next['payment_link_expiry_hours'] = $n > 0 ? $n : null;
        }
        if (array_key_exists('online_collection_method', $patch)) {
            $v = (string) $patch['online_collection_method'];
            $next['online_collection_method'] = in_array($v, CommerceConstants::COLLECTION_METHODS, true) ? $v : CommerceConstants::COLLECTION_PAYMENT_LINK;
        }
        if (array_key_exists('online_payment_provider', $patch)) {
            $v = (string) $patch['online_payment_provider'];
            $next['online_payment_provider'] = in_array($v, CommerceConstants::PROVIDERS, true) ? $v : CommerceConstants::PROVIDER_RAZORPAY;
        }
        if (array_key_exists('currency', $patch) && is_string($patch['currency'])
            && in_array(strtoupper($patch['currency']), CommerceConstants::CURRENCIES, true)) {
            $next['currency'] = strtoupper($patch['currency']);
        }
        if (! $next['online_enabled'] && ! $next['cod_enabled']) {
            $next['online_enabled'] = true;
        }

        $row = $this->row() ?? new CatalogCheckoutSetting;
        $row->fill($next)->save();

        return $next;
    }
}

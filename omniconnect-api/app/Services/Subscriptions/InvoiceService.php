<?php

namespace App\Services\Subscriptions;

use App\Mail\InvoiceMail;
use App\Models\BillingDetail;
use App\Models\Business;
use App\Models\Subscription;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlan;
use App\Models\User;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Our own (non-Razorpay) invoice for a subscription payment: supplier, customer, line item and an
 * inclusive GST split (CGST+SGST intra-state, IGST inter-state; Indian customers only).
 * Port of subscription.service getInvoiceData + constants/company.constants.
 */
class InvoiceService
{
    /** Supplier (the issuing company) — config('services.company.*'). */
    public static function company(): array
    {
        $c = (array) config('services.company', []);

        return [
            'legal_name' => $c['legal_name'] ?? config('app.name'),
            'brand_name' => config('app.name'),
            'address_line1' => $c['address_line1'] ?? '',
            'address_line2' => $c['address_line2'] ?? '',
            'city' => $c['city'] ?? '',
            'state' => $c['state'] ?? '',
            'zip' => $c['zip'] ?? '',
            'country' => $c['country'] ?? 'India',
            'gstin' => $c['gstin'] ?? '',
            'email' => $c['email'] ?? '',
            'phone' => $c['phone'] ?? '',
            'website' => $c['website'] ?? config('services.website_url'),
            'gst_rate' => (float) ($c['gst_rate'] ?? 18),
            'gst_sac_code' => (string) ($c['gst_sac_code'] ?? '9973'),
            'gst_inclusive' => filter_var($c['gst_inclusive'] ?? true, FILTER_VALIDATE_BOOL),
        ];
    }

    private static function round2(float $n): float
    {
        return round($n + PHP_FLOAT_EPSILON, 2);
    }

    public function data(SubscriptionPayment $payment): array
    {
        $company = self::company();
        $businessId = $payment->business_id;
        $subscription = $payment->subscription_id ? Subscription::system()->find($payment->subscription_id) : null;
        $billing = BillingDetail::withoutGlobalScope('business')->where('business_id', $businessId)->first();
        $business = Business::query()->find($businessId);

        $planName = $subscription?->plan_name ?? 'subscription';
        $cycle = $subscription?->billing_cycle ?? '';
        $quantity = $subscription?->quantity ?: 1;
        $plan = $subscription ? SubscriptionPlan::findFor($subscription->plan_name, $subscription->billing_cycle) : null;
        $planLabel = $plan?->display_name ?? trim(ucfirst($planName).' '.$cycle);

        $grandTotal = self::round2(($payment->amount ?? 0) / 100);
        $customerCountry = $billing?->country ?? $company['country'];
        $gstApplicable = PlanCatalog::isIndia($customerCountry);

        $subTotal = $grandTotal;
        $gstTotal = 0.0;
        if ($gstApplicable && $grandTotal > 0) {
            $subTotal = self::round2($grandTotal / (1 + $company['gst_rate'] / 100));
            $gstTotal = self::round2($grandTotal - $subTotal);
        }
        $supplierState = strtolower(trim($company['state']));
        $customerState = strtolower(trim((string) $billing?->state));
        $isInterState = $customerState !== '' && $customerState !== $supplierState;
        $cgst = $sgst = $igst = 0.0;
        if ($gstTotal > 0) {
            if ($isInterState) {
                $igst = $gstTotal;
            } else {
                $cgst = self::round2($gstTotal / 2);
                $sgst = self::round2($gstTotal - $cgst);
            }
        }

        $paidAt = $payment->payment_date ?? $payment->created_at;
        $invoiceNumber = 'INV-'.$paidAt->format('Ym').'-'.strtoupper(substr(str_replace('-', '', $payment->id), 0, 6));

        return [
            'invoice_number' => $invoiceNumber,
            'invoice_date' => $paidAt->toIso8601String(),
            'status' => $payment->status,
            'currency' => $payment->currency ?: 'INR',
            'supplier' => [
                'name' => $company['legal_name'],
                'brand' => $company['brand_name'],
                'address_lines' => array_values(array_filter([$company['address_line1'], $company['address_line2']])),
                'city' => $company['city'],
                'state' => $company['state'],
                'zip' => $company['zip'],
                'country' => $company['country'],
                'gstin' => $company['gstin'],
                'email' => $company['email'],
                'phone' => $company['phone'],
                'website' => $company['website'],
            ],
            'customer' => [
                'name' => $billing?->company_name ?? $business?->name ?? 'Customer',
                'contact_name' => $business?->name,
                'email' => $billing?->billing_email ?: $business?->email,
                'phone' => $billing?->billing_phone,
                'address_lines' => array_values(array_filter([$billing?->address_line1, $billing?->address_line2, $billing?->address_line3])),
                'city' => $billing?->city ?? '',
                'state' => $billing?->state ?? '',
                'zip' => $billing?->zip ?? '',
                'country' => $customerCountry,
                'gstin' => $billing?->tax_id,
            ],
            'items' => [[
                'description' => $planLabel,
                'hsn_sac' => $company['gst_sac_code'],
                'quantity' => $quantity,
                'unit_amount' => self::round2($subTotal / $quantity),
                'amount' => $subTotal,
            ]],
            'totals' => [
                'sub_total' => $subTotal,
                'gst_applicable' => $gstApplicable,
                'gst_inclusive' => $company['gst_inclusive'],
                'gst_rate' => $company['gst_rate'],
                'is_inter_state' => $isInterState,
                'cgst' => $cgst,
                'sgst' => $sgst,
                'igst' => $igst,
                'gst_total' => $gstTotal,
                'total' => $grandTotal,
                'amount_paid' => $payment->status === 'paid' ? $grandTotal : 0,
            ],
            'payment' => [
                'razorpay_payment_id' => $payment->razorpay_payment_id,
                'razorpay_order_id' => $payment->razorpay_order_id,
                'creem_transaction_id' => $payment->creem_transaction_id,
                'paid_at' => $paidAt->toIso8601String(),
            ],
            'plan' => ['name' => $planName, 'billing_cycle' => $cycle],
        ];
    }

    /** Sends to: the billing email when set, else the account owner, else the business email. */
    public function recipient(string $businessId): ?string
    {
        $billing = BillingDetail::withoutGlobalScope('business')->where('business_id', $businessId)->value('billing_email');
        if ($billing) {
            return $billing;
        }
        $business = Business::query()->find($businessId);
        $owner = $business?->owner_user_id ? User::query()->find($business->owner_user_id) : null;

        return $owner?->email ?: ($business?->email ?: null);
    }

    /**
     * Emails the invoice of a paid payment. At most 3 sends per invoice an hour.
     *
     * @return string the address it was sent to
     *
     * @throws BillingException
     */
    public function email(SubscriptionPayment $payment): string
    {
        if ($payment->status !== 'paid') {
            throw new BillingException('Only paid payments have an invoice to send.', 422);
        }
        $to = $this->recipient($payment->business_id);
        if (! $to) {
            throw new BillingException('Add a billing email in Billing details first.', 422);
        }
        $key = 'invoice-email:'.$payment->id;
        if (RateLimiter::tooManyAttempts($key, 3)) {
            throw new BillingException('This invoice was just sent. Try again in '.ceil(RateLimiter::availableIn($key) / 60).' minutes.', 429);
        }
        $data = $this->data($payment);
        try {
            Mail::to($to)->send(new InvoiceMail($data['invoice_number'], $this->html($data)));
        } catch (\Throwable $e) {
            Log::warning('Invoice email failed', ['payment_id' => $payment->id, 'error' => $e->getMessage()]);
            throw new BillingException('The invoice email could not be sent. Try again in a moment.', 502);
        }
        RateLimiter::hit($key, 3600);

        return $to;
    }

    /**
     * The invoice as a PDF file (dompdf, pure PHP: no browser or binary on the server). Only paid and refunded payments
     * have one. Remote files and scripts are off; the document is built from our own data only.
     *
     * @throws BillingException
     */
    public function pdf(SubscriptionPayment $payment): array
    {
        if (! in_array($payment->status, ['paid', 'refunded'], true)) {
            throw new BillingException('Only paid payments have an invoice.', 422);
        }
        $data = $this->data($payment);
        $options = new Options;
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setIsJavascriptEnabled(false);
        $options->setDefaultFont('DejaVu Sans');
        $options->setTempDir(sys_get_temp_dir());
        $options->setFontCache(storage_path('framework/cache'));
        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($this->pdfHtml($data), 'UTF-8');
        $dompdf->setPaper('A4');
        $dompdf->render();
        $dompdf->addInfo('Title', $data['invoice_number']);

        return ['file_name' => $data['invoice_number'].'.pdf', 'content' => (string) $dompdf->output()];
    }

    /** The PDF layout: tables only (dompdf has no flexbox), the same content as html(). */
    private function pdfHtml(array $d): string
    {
        $e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $money = fn ($v) => $e($d['currency']).' '.number_format((float) $v, 2);
        $s = $d['supplier'];
        $c = $d['customer'];
        $t = $d['totals'];
        $addr = fn (array $p) => implode('<br>', array_map($e, array_filter(array_merge(
            $p['address_lines'], [trim($p['city'].' '.$p['zip']), $p['state'], $p['country']]
        ))));
        $lines = '';
        foreach ($d['items'] as $item) {
            $lines .= "<tr><td>{$e($item['description'])}</td><td>{$e($item['hsn_sac'])}</td><td class=\"r\">{$e($item['quantity'])}</td>"
                ."<td class=\"r\">{$money($item['unit_amount'])}</td><td class=\"r\">{$money($item['amount'])}</td></tr>";
        }
        $taxRows = '';
        if ($t['gst_applicable'] && $t['gst_total'] > 0) {
            $half = $t['gst_rate'] / 2;
            $taxRows = $t['is_inter_state']
                ? "<tr><td colspan=\"4\">IGST @ {$e($t['gst_rate'])}%</td><td class=\"r\">{$money($t['igst'])}</td></tr>"
                : "<tr><td colspan=\"4\">CGST @ {$e($half)}%</td><td class=\"r\">{$money($t['cgst'])}</td></tr>"
                    ."<tr><td colspan=\"4\">SGST @ {$e($half)}%</td><td class=\"r\">{$money($t['sgst'])}</td></tr>";
        }
        $note = $t['gst_applicable'] && $t['gst_inclusive'] ? '<p class="muted">Prices include GST.</p>' : '';
        $supplierContact = implode(' · ', array_map($e, array_filter([$s['email'], $s['phone'], $s['website']])));
        $customerContact = implode('<br>', array_map($e, array_filter([$c['email'], $c['phone']])));
        $supplierGstin = $s['gstin'] ? '<br>GSTIN: '.$e($s['gstin']) : '';
        $customerGstin = $c['gstin'] ? '<br>GSTIN: '.$e($c['gstin']) : '';
        $title = $t['gst_applicable'] ? 'Tax invoice' : 'Invoice';
        $reference = $d['payment']['razorpay_payment_id'] ?? $d['payment']['creem_transaction_id'] ?? '';
        $referenceLine = $reference ? '<p class="muted">Payment reference: '.$e($reference).'</p>' : '';

        return <<<HTML
<!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8"><title>{$e($d['invoice_number'])}</title>
<style>
@page{margin:36px 40px}body{font-family:"DejaVu Sans",sans-serif;color:#1f2937;font-size:11px}
h1{font-size:20px;margin:0 0 2px}.muted{color:#6b7280}.r{text-align:right}
table{width:100%;border-collapse:collapse}.parties td{vertical-align:top;width:50%;padding:0}
.items{margin-top:22px}.items th,.items td{padding:7px 6px;border-bottom:1px solid #e5e7eb;text-align:left}
.items th{background:#f3f4f6;font-weight:bold}.items .r{text-align:right}.total td{font-weight:bold;font-size:12px;border-bottom:2px solid #1f2937}
.label{font-size:9px;text-transform:uppercase;letter-spacing:1px;color:#6b7280}
</style></head><body>
<table class="parties"><tr>
<td><h1>{$e($title)}</h1><div class="muted">{$e($s['brand'])}</div></td>
<td class="r"><strong>{$e($d['invoice_number'])}</strong><br>Date: {$e(substr($d['invoice_date'], 0, 10))}<br>Status: {$e(ucfirst((string) $d['status']))}</td>
</tr></table>
<br>
<table class="parties"><tr>
<td><div class="label">From</div><strong>{$e($s['name'])}</strong><br>{$addr($s)}{$supplierGstin}<br>{$supplierContact}</td>
<td><div class="label">Bill to</div><strong>{$e($c['name'])}</strong><br>{$addr($c)}{$customerGstin}<br>{$customerContact}</td>
</tr></table>
<table class="items">
<thead><tr><th>Description</th><th>SAC</th><th class="r">Qty</th><th class="r">Unit price</th><th class="r">Amount</th></tr></thead>
<tbody>
{$lines}
<tr><td colspan="4">Sub total</td><td class="r">{$money($t['sub_total'])}</td></tr>
{$taxRows}
<tr class="total"><td colspan="4">Total</td><td class="r">{$money($t['total'])}</td></tr>
<tr><td colspan="4">Amount paid</td><td class="r">{$money($t['amount_paid'])}</td></tr>
</tbody></table>
{$note}
{$referenceLine}
</body></html>
HTML;
    }

    /** A printable, self-contained HTML invoice (browser "Save as PDF"). */
    public function html(array $d): string
    {
        $e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $money = fn ($v) => $e($d['currency']).' '.number_format((float) $v, 2);
        $s = $d['supplier'];
        $c = $d['customer'];
        $t = $d['totals'];
        $item = $d['items'][0];
        $addr = fn (array $p) => implode('<br>', array_map($e, array_filter(array_merge(
            $p['address_lines'], [trim($p['city'].' '.$p['zip']), $p['state'], $p['country']]
        ))));

        $taxRows = '';
        if ($t['gst_applicable'] && $t['gst_total'] > 0) {
            $half = $t['gst_rate'] / 2;
            $taxRows = $t['is_inter_state']
                ? "<tr><td colspan=\"4\">IGST @ {$e($t['gst_rate'])}%</td><td class=\"r\">{$money($t['igst'])}</td></tr>"
                : "<tr><td colspan=\"4\">CGST @ {$e($half)}%</td><td class=\"r\">{$money($t['cgst'])}</td></tr>"
                    ."<tr><td colspan=\"4\">SGST @ {$e($half)}%</td><td class=\"r\">{$money($t['sgst'])}</td></tr>";
        }
        $supplierGstin = $s['gstin'] ? '<br>GSTIN: '.$e($s['gstin']) : '';
        $customerGstin = $c['gstin'] ? '<br>GSTIN: '.$e($c['gstin']) : '';
        $title = $t['gst_applicable'] ? 'Tax Invoice' : 'Invoice';

        return <<<HTML
<!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8"><title>{$e($d['invoice_number'])}</title>
<style>
body{font-family:Arial,Helvetica,sans-serif;color:#1f2937;margin:40px;font-size:13px}
h1{font-size:22px;margin:0 0 4px}table{width:100%;border-collapse:collapse;margin-top:24px}
th,td{padding:8px;border-bottom:1px solid #e5e7eb;text-align:left}th{background:#f9fafb}.r{text-align:right}
.grid{display:flex;justify-content:space-between;gap:24px;margin-top:24px}.muted{color:#6b7280}.total td{font-weight:bold}
</style></head><body>
<h1>{$e($title)}</h1>
<div class="muted">{$e($d['invoice_number'])} · {$e(substr($d['invoice_date'], 0, 10))} · {$e(strtoupper($d['status']))}</div>
<div class="grid">
<div><strong>{$e($s['name'])}</strong><br>{$addr($s)}{$supplierGstin}<br>{$e($s['email'])} {$e($s['phone'])}</div>
<div><span class="muted">Bill to</span><br><strong>{$e($c['name'])}</strong><br>{$addr($c)}{$customerGstin}<br>{$e($c['email'])}</div>
</div>
<table>
<thead><tr><th>Description</th><th>SAC</th><th class="r">Qty</th><th class="r">Unit</th><th class="r">Amount</th></tr></thead>
<tbody>
<tr><td>{$e($item['description'])}</td><td>{$e($item['hsn_sac'])}</td><td class="r">{$e($item['quantity'])}</td><td class="r">{$money($item['unit_amount'])}</td><td class="r">{$money($item['amount'])}</td></tr>
<tr><td colspan="4">Sub total</td><td class="r">{$money($t['sub_total'])}</td></tr>
{$taxRows}
<tr class="total"><td colspan="4">Total</td><td class="r">{$money($t['total'])}</td></tr>
<tr><td colspan="4">Amount paid</td><td class="r">{$money($t['amount_paid'])}</td></tr>
</tbody></table>
<p class="muted">Payment reference: {$e($d['payment']['razorpay_payment_id'] ?? $d['payment']['creem_transaction_id'] ?? '')}</p>
</body></html>
HTML;
    }
}

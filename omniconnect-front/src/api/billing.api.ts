import { http } from "@/lib/http"
import type { ListParams } from "@/types/api"

/** Invoice address (PUT /billing/details body and `billing_info` on GET). */
export interface BillingInfo {
  company_name: string
  /** Invoices are emailed here; the account owner when empty. */
  billing_email?: string | null
  billing_phone?: string | null
  address_line1: string
  address_line2?: string | null
  address_line3?: string | null
  city: string
  zip: string
  state: string
  country: string
  /** GSTIN; required when the country is India. */
  tax_id?: string | null
}

export type BillingProvider = "razorpay" | "creem" | "shopify"

export interface BillingDetailsResponse {
  billing_info: (BillingInfo & { id?: string; updated_at?: string }) | null
  contact: { name?: string | null; email?: string | null; phone_number?: string | null }
  /** Razorpay bills in INR (India); Creem bills in USD or EUR (everywhere else). */
  checkout_provider: BillingProvider
  checkout_currency: string | null
}

/** Volumes and cost for one bucket (cost in `currency` units, null when Meta didn't report it). */
export interface MetaChargeRow {
  cost: number | null
  volume: number
  paid_volume: number
  free_volume: number
}

export interface MetaCharges {
  source: "meta" | "estimate"
  meta_error: string | null
  currency: string | null
  cost_available: boolean
  timezone: string
  from_date: string
  to_date: string
  totals: MetaChargeRow
  by_category: (MetaChargeRow & { category: string })[]
  by_country: (MetaChargeRow & { country: string })[]
  daily: (MetaChargeRow & { date: string; cost_by_category: Record<string, number>; volume_by_category: Record<string, number> })[]
}

export type BillingCycle = "monthly" | "annual"

/** GET /subscriptions/plans row: one per (plan_name, billing_cycle). INR in paise, USD/EUR in cents. */
export interface SubscriptionPlan {
  plan_name: string
  billing_cycle: BillingCycle
  display_name: string
  /** INR, paise, pre-tax (Razorpay). */
  amount: number
  amount_usd_cents: number | null
  amount_eur_cents: number | null
  total_count: number
  razorpay_plan_id: string | null
  creem_product_id_usd: string | null
  creem_product_id_eur: string | null
  feature_highlights: { label: string; description?: string }[] | null
  entitlements?: Entitlements | null
}

export interface SubscriptionPaymentRow {
  id: string
  subscription_id: string
  /** Smallest currency unit (paise / cents). */
  amount: number
  currency: string
  status: "paid" | "failed" | "refunded" | string
  payment_date: string | null
  failure_reason?: string | null
  plan_name?: string | null
  billing_cycle?: BillingCycle | null
  provider?: BillingProvider | null
  created_at: string
}

/** GET /subscriptions/payments/{id}/invoice. Amounts in major units (rupees / dollars). */
export interface InvoiceData {
  invoice_number: string
  invoice_date: string
  status: string
  currency: string
  customer: { name: string; email?: string | null; phone?: string | null; address_lines: string[]; city: string; state: string; zip: string; country: string; gstin?: string | null }
  items: { description: string; quantity: number; unit_amount: number; amount: number }[]
  totals: { sub_total: number; gst_applicable: boolean; gst_rate: number; gst_total: number; total: number; amount_paid: number }
}

export interface CurrentSubscription {
  id: string
  plan_name: string
  billing_cycle: BillingCycle
  status: string
  provider: BillingProvider
  currency: string
  current_start: string | null
  current_end: string | null
  charge_at: string | null
  cancel_at_cycle_end: boolean
  scheduled_billing_cycle: BillingCycle | null
  quantity: number
  paid_count: number
  remaining_count: number
  total_count: number
  created_at: string
  payments: SubscriptionPaymentRow[]
  pending_change: { id: string; plan_name: string; billing_cycle: BillingCycle; provider: BillingProvider; short_url: string | null; created_at: string | null } | null
  /** plan_name differs from the current one when the switch moves to another tier. */
  scheduled_change: { id: string; plan_name?: string; billing_cycle: BillingCycle; starts_at: string | null } | null
}

export interface AccessStatus {
  has_access: boolean
  status: "subscribed" | "trial" | "expired"
  is_trial: boolean
  trial_ends_at: string | null
  trial_days_left: number
  has_active_subscription: boolean
  plan_name: string | null
  plan_display_name: string | null
  /** The tier whose limits apply now (a trial gets Pro's); null when lapsed. */
  tier?: string | null
  tier_name?: string | null
}

export interface Entitlements {
  limits: Record<string, number | null>
  features: Record<string, boolean>
  channel_types?: string[]
  chatbot_node_types?: string[]
  /** The tier in force ("pro" during a trial); null when the account has no access. */
  plan?: string | null
  is_trial?: boolean
}

export type TierCurrency = "INR" | "USD" | "EUR"

/** GET /subscriptions/tiers row. Prices in minor units; null amount = not on sale in that currency. */
export interface PlanTier {
  plan_name: string
  name: string
  description: string
  rank: number
  /** No price anywhere yet: shown as "Contact us". */
  contact_only: boolean
  prices: Record<BillingCycle, Record<TierCurrency, { amount: number | null; purchasable: boolean }>>
  limits: Record<string, number | null>
  features: Record<string, boolean>
  channel_types: string[]
  highlights: { label: string; description?: string | null }[]
}

export interface TiersResponse {
  tiers: PlanTier[]
  current_plan: string | null
  contact_url: string | null
  labels: { limits: Record<string, string>; features: Record<string, string>; channels: Record<string, string> }
}

export interface LimitOverage {
  key: string
  label: string
  used: number
  limit: number
}

/** GET /subscriptions/change-preview. */
export interface ChangePreview {
  from_plan: string | null
  to_plan: string
  billing_cycle: BillingCycle
  direction: "upgrade" | "downgrade" | "same" | "new"
  effective: "now" | "next_cycle"
  starts_at: string | null
  prorated: boolean
  purchasable: boolean | null
  over_limits: LimitOverage[]
  lost_features: { key: string; label: string }[]
  /** A downgrade over the target's limits is refused until usage is lowered. */
  blocked: boolean
}

export interface PaymentMethod {
  method: string | null
  card?: { network?: string | null; last4?: string | null; type?: string | null }
  upi?: { vpa?: string | null }
  bank?: string
  wallet?: string
}

/** POST /subscriptions and /subscriptions/change body. */
export interface PlanChoiceBody {
  plan_name: string
  billing_cycle: BillingCycle
  currency?: "USD" | "EUR"
}

/** Checkout result: Razorpay (short_url + razorpay_key_id), Creem (short_url = checkout page), or a scheduled Creem cycle switch (short_url null). */
export interface CheckoutResult {
  subscription: { id: string; razorpay_subscription_id?: string | null; provider?: BillingProvider; status?: string }
  short_url: string | null
  razorpay_key_id?: string | null
  /** Plan changes: "now" (Creem upgrade, prorated) or "next_cycle". */
  effective?: "now" | "next_cycle"
  starts_at?: string | null
}

export const billingApi = {
  details: () => http.get<BillingDetailsResponse>("/billing/details"),
  updateDetails: (body: BillingInfo) => http.put<BillingInfo>("/billing/details", body),
  charges: (params: { from_date: string; to_date: string }) => http.get<MetaCharges>("/billing/charges", params),
}

export const subscriptionsApi = {
  plans: () => http.get<SubscriptionPlan[]>("/subscriptions/plans"),
  access: () => http.get<AccessStatus>("/subscriptions/access"),
  entitlements: () => http.get<Entitlements>("/subscriptions/entitlements"),
  tiers: () => http.get<TiersResponse>("/subscriptions/tiers"),
  changePreview: (params: { plan_name: string; billing_cycle: BillingCycle }) => http.get<ChangePreview>("/subscriptions/change-preview", params),
  current: () => http.get<CurrentSubscription | null>("/subscriptions/current"),
  usage: () => http.get<Record<string, { used: number; limit: number | null }>>("/subscriptions/usage"),
  paymentMethod: () => http.get<PaymentMethod | null>("/subscriptions/payment-method"),
  payments: (params?: ListParams & { status?: "paid" | "failed" | "refunded" }) => http.list<SubscriptionPaymentRow>("/subscriptions/payments", params),
  subscribe: (body: PlanChoiceBody) => http.post<CheckoutResult>("/subscriptions", body),
  change: (body: PlanChoiceBody) => http.post<CheckoutResult>("/subscriptions/change", body),
  cancelChange: () => http.post("/subscriptions/change/cancel"),
  cancel: (body?: { cancel_at_cycle_end?: boolean }) => http.post("/subscriptions/cancel", body),
  portal: () => http.get<{ url: string }>("/subscriptions/creem-portal"),
  invoiceUrl: (paymentId: string) => http.get<{ url: string }>(`/subscriptions/payments/${paymentId}/invoice-url`),
  /** Our own invoice rendered as HTML (works for every provider). */
  /** Our invoice data (GET …/invoice without format=html). */
  invoice: (paymentId: string) => http.get<InvoiceData>(`/subscriptions/payments/${paymentId}/invoice`),
  /** Emails the invoice again (billing email, else the account owner). At most 3 an hour per invoice. */
  emailInvoice: (paymentId: string) => http.post<{ sent_to: string }>(`/subscriptions/payments/${paymentId}/invoice/email`),
  invoiceHtml: (paymentId: string) => http.blob(`/subscriptions/payments/${paymentId}/invoice`, { format: "html" }),
  /** Our invoice as a PDF file (paid and refunded payments). */
  invoicePdf: (paymentId: string) => http.blob(`/subscriptions/payments/${paymentId}/invoice`, { format: "pdf" }),
  verifyPayment: (body: Record<string, string>) => http.post<{ verified: boolean; starts_at: string | null }>("/subscriptions/verify-payment", body),
  verifyCreem: (body: Record<string, string>) => http.post<{ verified: boolean }>("/subscriptions/verify-creem-payment", body),
  verifyShopifyAddon: (addonId: string) => http.post<{ id: string; status: string }>("/connectors/shopify/addon/verify", { addon_id: addonId }),
}

/** Amount in the smallest unit (paise / cents) → display string. */
export function formatMinor(amount: number | null | undefined, currency: string) {
  return new Intl.NumberFormat(currency === "INR" ? "en-IN" : "en-US", { style: "currency", currency, maximumFractionDigits: 2 }).format((amount ?? 0) / 100)
}

/** The plan price in the currency the business is billed in. */
export function planPrice(plan: SubscriptionPlan, currency: string): number | null {
  if (currency === "INR") return plan.amount
  if (currency === "EUR") return plan.amount_eur_cents
  return plan.amount_usd_cents
}

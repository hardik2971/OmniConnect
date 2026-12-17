import { http } from "@/lib/http"
import { crud } from "@/api/crud"
import type { ListParams } from "@/types/api"
import type { DiscountCode, IntegrationStatus, Order, PaymentRequest, PaymentTransaction, Product } from "@/types/models"

// ─── Products / Meta catalog ─────────────────────────────────────────────────

/** Body of `POST /products` and `PATCH /products/{id}`. */
export interface ProductBody {
  name: string
  price?: number | null
  sale_price?: number | null
  currency?: string | null
  sku?: string | null
  stock?: number | null
  retailer_id?: string | null
  image_url?: string | null
  product_url?: string | null
  description?: string | null
  is_active?: boolean
}

export interface CatalogSyncResult {
  synced: number
  failed: number
  errors: Record<string, string>
}

export const productsApi = {
  ...crud<Product, ProductBody, Partial<ProductBody>>("/products"),
  /** Push products (all when `ids` is omitted) to the connected WhatsApp catalog. */
  catalogSync: (ids?: string[]) => http.post<CatalogSyncResult>("/products/catalog-sync", ids ? { ids } : {}),
}

export interface MetaCatalog {
  connected: boolean
  catalog_id: string | null
  catalog_name: string | null
  connected_at: string | null
  available: { id: string; name: string; product_count?: number }[]
  error: string | null
}

export const catalogApi = {
  get: () => http.get<MetaCatalog>("/settings/whatsapp-business-account/catalog"),
  sets: () => http.get<{ id: string; name: string; product_count?: number }[]>("/settings/whatsapp-business-account/catalog/sets"),
  connect: (body: { catalog_id: string }) => http.post<MetaCatalog>("/settings/whatsapp-business-account/catalog/connect", body),
  disconnect: () => http.delete<MetaCatalog>("/settings/whatsapp-business-account/catalog"),
}

// ─── Discount codes ──────────────────────────────────────────────────────────

export interface DiscountCodeBody {
  type: "percent" | "fixed"
  value: number
  /** Left out: the API makes one. */
  code?: string
  currency?: string
  valid_days?: number | null
  min_order_amount?: number | null
  max_uses?: number | null
  once_per_customer?: boolean
}

export interface DiscountCheck {
  valid: boolean
  error: string | null
  amount: number
  label: string | null
}

export const discountsApi = {
  list: (params?: ListParams & { state?: "active" | "ended" }) => http.list<DiscountCode>("/discount-codes", params),
  create: (body: DiscountCodeBody) => http.post<DiscountCode>("/discount-codes", body),
  setActive: (id: string, is_active: boolean) => http.patch<DiscountCode>(`/discount-codes/${id}`, { is_active }),
  remove: (id: string) => http.delete(`/discount-codes/${id}`),
  check: (params: { code: string; subtotal: number; currency?: string; contact_id?: string }) => http.get<DiscountCheck>("/discount-codes/check", params),
}

// ─── WooCommerce ─────────────────────────────────────────────────────────────

export interface WooStatus extends IntegrationStatus {
  connected: boolean
  store_url?: string
  store_name?: string | null
  currency?: string | null
  order_messages?: boolean
  /** idle | running | failed */
  sync_status?: string
  sync_error?: string | null
  last_synced_at?: string | null
  connected_at?: string | null
  products_count?: number
  orders_count?: number
}

export interface WooOrder {
  id: string
  order_number: string | null
  contact_id: string | null
  customer_name: string | null
  customer_phone: string | null
  email: string | null
  currency: string | null
  total_price: string | null
  discount_total: string | null
  status: string | null
  payment_method: string | null
  line_items: { name: string; quantity: number; total: string | null; sku: string | null }[] | null
  ordered_at: string | null
}

export const wooApi = {
  status: () => http.get<WooStatus>("/connectors/woocommerce/status"),
  connect: (body: { store_url: string; consumer_key: string; consumer_secret: string }) => http.post<WooStatus>("/connectors/woocommerce/connect", body),
  settings: (body: { order_messages: boolean }) => http.put<WooStatus>("/connectors/woocommerce/settings", body),
  sync: () => http.post<WooStatus>("/connectors/woocommerce/sync"),
  disconnect: () => http.post<WooStatus>("/connectors/woocommerce/disconnect"),
  orders: (params?: ListParams & { status?: string }) => http.list<WooOrder>("/connectors/woocommerce/orders", params),
}

// ─── Orders ──────────────────────────────────────────────────────────────────

/** API order statuses (`CommerceConstants::ORDER_STATUSES`). */
export const ORDER_STATUSES = ["pending", "processing", "completed", "cancelled"] as const
export type OrderStatus = (typeof ORDER_STATUSES)[number]
/** API payment statuses (`CommerceConstants::PAYMENT_STATUSES`). */
export const ORDER_PAYMENT_STATUSES = ["unpaid", "paid", "refunded"] as const

/** Body of `POST /orders` (an order added by hand). */
export interface NewOrderBody {
  contact_id: string
  items: { product_id: string; quantity: number }[]
  discount_code?: string | null
  shipping_amount?: number | null
  shipping_address?: string | null
  note?: string | null
  status?: OrderStatus
  payment_status?: "unpaid" | "paid"
  payment_method?: "online" | "cod" | null
  notify?: boolean
}

export const ordersApi = {
  list: (params?: ListParams & { status?: string; payment_status?: string }) => http.list<Order>("/orders", params),
  create: (body: NewOrderBody) => http.post<Order>("/orders", body),
  /** CSV export of every order matching the filters. */
  export: (body: { search?: string; status?: string; payment_status?: string }) =>
    http.post<{ filename: string; content_type: string; csv: string; count: number }>("/orders/export", { ...body, format: "csv" }),
  setStatus: (id: string, status: OrderStatus) => http.patch<Order>(`/orders/${id}/status`, { status }),
  paymentRequest: (id: string, kind?: "payment_link" | "qr_code") => http.post<Order>(`/orders/${id}/payment-request`, kind ? { kind } : {}),
  refreshPayment: (id: string) => http.post<Order>(`/orders/${id}/refresh-payment`),
  refund: (id: string, body?: { amount?: number }) => http.post<Order>(`/orders/${id}/refund`, body ?? {}),
  codCollected: (id: string) => http.post<Order>(`/orders/${id}/cod-collected`),
}

// ─── Order automations ───────────────────────────────────────────────────────

export interface TemplateStatusRow {
  key: string
  name: string
  label?: string
  category?: string
  /** approved | pending | rejected | missing */
  status: string
}

/** Per-event template choice (order automations and Shopify automations share this shape). */
export interface AutomationTemplateRow {
  event_key: string
  mode: "default" | "custom"
  template_name: string | null
  variable_mapping: Record<string, string>
  available_vars?: string[]
}

export interface OrderAutomationSettings {
  order_placed_enabled: boolean
  order_processing_enabled: boolean
  order_completed_enabled: boolean
  order_cancelled_enabled: boolean
  payment_link_enabled: boolean
  payment_received_enabled: boolean
  refund_enabled: boolean
}

export const orderAutomationsApi = {
  settings: () => http.get<OrderAutomationSettings>("/order-automations/settings"),
  updateSettings: (body: Partial<OrderAutomationSettings>) => http.put<OrderAutomationSettings>("/order-automations/settings", body),
  templates: () => http.get<{ templates: TemplateStatusRow[] }>("/order-automations/templates").then((r) => r?.templates ?? []),
  provisionTemplates: () => http.post<{ templates: TemplateStatusRow[] }>("/order-automations/templates/provision"),
  automationTemplates: () =>
    http
      .get<{ templates: AutomationTemplateRow[]; variables?: Record<string, string> }>("/order-automations/automation-templates")
      .then((r) => r?.templates ?? []),
  updateAutomationTemplates: (templates: AutomationTemplateRow[]) =>
    http.put<{ templates: AutomationTemplateRow[] }>("/order-automations/automation-templates", { templates }),
}

// ─── Checkout + storefront ───────────────────────────────────────────────────

export interface CheckoutSettings {
  online_enabled: boolean
  cod_enabled: boolean
  auto_send_payment_link: boolean
  collect_address: boolean
  address_capture_method: "whatsapp_flow" | "chatbot" | "text"
  address_flow_id: string | null
  address_bot_flow_id: string | null
  cod_confirmation_required: boolean
  cod_max_amount: number | null
  payment_link_expiry_hours: number | null
  online_collection_method: "payment_link" | "qr_code"
  online_payment_provider: "razorpay" | "creem"
  /** Store currency (ISO 4217) products and orders default to. */
  currency: string
}

export interface Storefront {
  phone_number: string | null
  display_name: string | null
  channel_connected: boolean
  catalog_connected: boolean
  catalog_id: string | null
  catalog_name: string | null
  chat_link: string | null
  catalog_link: string | null
  share_link: string | null
  share_text: string | null
  qr_svg: string | null
  products_count: number
  active_products_count: number
  currency: string
}

export const checkoutApi = {
  settings: () => http.get<CheckoutSettings>("/checkout/settings"),
  updateSettings: (body: Partial<CheckoutSettings>) => http.put<CheckoutSettings>("/checkout/settings", body),
  storefront: () => http.get<Storefront>("/checkout/storefront"),
  addressFlow: () => http.get<{ exists: boolean; published: boolean; flow_id: string | null; name: string }>("/checkout/address-flow"),
  provisionAddressFlow: () => http.post<{ published: boolean }>("/checkout/address-flow/provision"),
}

// ─── Payments (Razorpay / Creem) ─────────────────────────────────────────────

/** Razorpay and Creem expose identical payment surfaces. */
export type PaymentProvider = "razorpay" | "creem"
export type PaymentKind = "payment_link" | "qr_code"

/** `GET /payments/{provider}/summary`: Razorpay sums are in paise, Creem sums in cents. */
export interface PaymentSummary {
  currency?: string | null
  collected_today_paise?: number
  collected_30d_paise?: number
  collected_today_cents?: number
  collected_30d_cents?: number
  payments_30d: number
  active_qr_codes: number
  active_links: number
}

/** Body of `POST /payments/{provider}/requests` (amount in major units). */
export interface PaymentRequestBody {
  kind: PaymentKind
  amount?: number | null
  description: string
  name?: string | null
  contact_id?: string | null
  send?: boolean
  message?: string | null
  usage?: "single_use" | "multiple_use"
  expiry_minutes?: number | null
  /** Creem only: what is being sold (needed when the account sells more than one category). */
  tax_category?: string | null
}

export function paymentsApi(provider: PaymentProvider) {
  const base = `/payments/${provider}`
  return {
    summary: () => http.get<PaymentSummary>(`${base}/summary`),
    requests: (params?: ListParams & { kind?: PaymentKind; status?: string }) => http.list<PaymentRequest>(`${base}/requests`, params),
    request: (id: string) => http.get<PaymentRequest>(`${base}/requests/${id}`),
    /** The QR image bytes (PNG), not JSON. */
    qr: (id: string) => http.blob(`${base}/requests/${id}/qr`),
    transactions: (params?: ListParams & { status?: string; kind?: PaymentKind }) => http.list<PaymentTransaction>(`${base}/transactions`, params),
    update: (id: string, body: { name?: string | null; expires_at?: string | null }) => http.patch<PaymentRequest>(`${base}/requests/${id}`, body),
    create: (body: PaymentRequestBody) => http.post<PaymentRequest>(`${base}/requests`, body),
    /** Send into the contact's latest chat (or a given conversation). */
    send: (id: string, body: { contact_id?: string; conversation_id?: string; message?: string }) =>
      http.post<PaymentRequest>(`${base}/requests/${id}/send`, body),
    close: (id: string) => http.post<PaymentRequest>(`${base}/requests/${id}/close`),
    refresh: (id: string) => http.post<PaymentRequest>(`${base}/requests/${id}/refresh`),
    /** `paymentId` is the provider payment id (Razorpay pay_…, Creem transaction id). Creem refunds in full only. */
    refund: (paymentId: string, body?: { amount?: number }) => http.post(`${base}/transactions/${paymentId}/refund`, body ?? {}),
  }
}

export interface PaymentConnectionStatus extends IntegrationStatus {
  mode?: string | null
  key_id_masked?: string | null
  api_key_masked?: string | null
  has_webhook_secret?: boolean
  qr_codes_enabled?: boolean | null
  currency?: string | null
  tax_mode?: string | null
  tax_categories?: string[]
  last_checked_at?: string | null
  last_webhook_at?: string | null
  last_webhook_error?: string | null
}

/** Razorpay: key_id, key_secret, webhook_secret. Creem: api_key, webhook_secret, currency, tax_mode, tax_categories[]. */
export type PaymentConnectBody = Record<string, string | string[]>

export function paymentConnectionApi(provider: PaymentProvider) {
  const base = `/connectors/${provider}`
  return {
    status: () => http.get<PaymentConnectionStatus>(`${base}/status`),
    setup: () => http.get<{ webhook_url: string; webhook_events: string[] }>(`${base}/setup`),
    connect: (body: PaymentConnectBody) => http.post<PaymentConnectionStatus>(`${base}/connect`, body),
    recheck: () => http.post<PaymentConnectionStatus>(`${base}/recheck`),
    disconnect: () => http.post<PaymentConnectionStatus>(`${base}/disconnect`),
  }
}

// ─── Buyer receipt (public, no session) ─────────────────────────────────────

/** What /pay/complete shows a buyer: read from our records, which the verified webhook updates. */
export interface PublicPaymentStatus {
  provider: PaymentProvider
  result: "paid" | "pending" | "failed"
  status: string
  amount: number | null
  currency: string
  description: string | null
  merchant: string | null
  paid_at: string | null
}

export const publicPaymentApi = {
  status: (provider: PaymentProvider, requestId: string) =>
    http.get<PublicPaymentStatus>(`/connectors/${provider}/requests/${requestId}/public-status`),
}

// ─── Shopify ─────────────────────────────────────────────────────────────────

export interface ShopifyStatus extends IntegrationStatus {
  shop_domain?: string | null
  shop_name?: string | null
  shop_email?: string | null
  currency?: string | null
  scope?: string | null
  /** false: the store was connected before we asked for this. Reconnect once to allow it. */
  permissions?: { import_orders: boolean; fulfil_orders: boolean; discounts: boolean }
}

export interface ShopifyOrder {
  id: string
  contact_id?: string | null
  order_number?: string | null
  customer_name?: string | null
  customer_phone?: string | null
  email?: string | null
  total_price: number | string | null
  currency?: string | null
  financial_status?: string | null
  fulfillment_status?: string | null
  payment_gateway?: string | null
  is_cod?: boolean
  cod_status?: string | null
  item_count?: number
  order_status_url?: string | null
  confirmation_sent_at?: string | null
  shipment_sent_at?: string | null
  line_items?: ShopifyLineItem[]
  tracking?: { number?: string | null; url?: string | null; company?: string | null } | null
  cancelled_at?: string | null
  /** When it was placed in Shopify. */
  placed_at?: string | null
  created_at: string
}

export interface ShopifyLineItem {
  title: string | null
  quantity: number
  price: string | null
  sku?: string
  variant_title?: string
  image_url?: string
}

export interface ShopifyAddress {
  name?: string | null
  first_name?: string | null
  last_name?: string | null
  company?: string | null
  address1?: string | null
  address2?: string | null
  city?: string | null
  province?: string | null
  zip?: string | null
  country?: string | null
  country_code?: string | null
  phone?: string | null
}

/** `GET /connectors/shopify/orders/{id}`. */
export interface ShopifyOrderDetail extends ShopifyOrder {
  details: {
    subtotal_price?: string | null
    total_tax?: string | null
    total_discounts?: string | null
    total_shipping?: string | null
    shipping_address?: ShopifyAddress | null
    billing_address?: ShopifyAddress | null
    note?: string | null
    tags?: string[]
    cancel_reason?: string | null
  }
  shop_domain: string
  admin_url: string
  can_fulfil: boolean
  /** The store has to allow managing fulfilments once (reconnect). */
  fulfil_needs_permission: boolean
}

export interface FulfilBody {
  tracking_number?: string
  tracking_company?: string
  tracking_url?: string
  notify_customer?: boolean
}

/** Copy of past orders (`GET|POST /connectors/shopify/orders/sync`). */
export interface ShopifyOrderSync {
  connected: boolean
  needs_permission: boolean
  syncing: boolean
  status: "idle" | "running" | "failed" | null
  error: string | null
  imported_count: number
  last_synced_at: string | null
  /** Shopify lists only this many days back. */
  history_days: number
  orders_count: number
}

export interface ShopifyCart {
  id: string
  customer_name?: string | null
  customer_phone?: string | null
  email?: string | null
  total_price: number | string | null
  currency?: string | null
  recovery_url?: string | null
  line_items?: unknown[]
  /** pending | processing | recovered | completed | cancelled | failed */
  status: string
  scheduled_for?: string | null
  recovery_sent_at?: string | null
  created_at: string
}

export interface ShopifyStats {
  currency?: string | null
  revenue?: number
  recovered_revenue?: number
  orders: { total: number; cod_pending: number; cod_confirmed: number; cod_cancelled: number }
  carts: { total: number; recovered: number; completed: number; pending: number; reminded?: number }
  /** What all abandoned carts were worth. */
  abandoned_value?: number
}

export interface ShopifySettings {
  order_confirmation_enabled: boolean
  shipment_enabled: boolean
  cod_enabled: boolean
  abandoned_cart_enabled: boolean
  order_in_progress_enabled: boolean
  order_on_hold_enabled: boolean
  order_delivered_enabled: boolean
  payment_pending_enabled: boolean
  payment_received_enabled: boolean
  abandoned_cart_delay_minutes: number
}

export interface ShopifyAddonState {
  connected: boolean
  shop_domain?: string | null
  price?: number
  currency?: string
  automations_active: boolean
  source?: string | null
  addon?: { id: string; status: string; current_period_end?: string | null; is_test?: boolean; confirmation_url?: string | null } | null
}

/** The copy of the store's products in our catalog. */
export interface ShopifyProducts {
  connected: boolean
  /** The store was connected before we asked for products: it has to approve that once. */
  needs_permission: boolean
  syncing: boolean
  error: string | null
  last_synced_at: string | null
  products_count: number
}

export const shopifyApi = {
  /** With `shop`: the consent URL for that store. Without: the Shopify App Store listing. */
  connectUrl: (shop?: string) => http.get<{ url: string }>("/connectors/shopify/connect", { shop }),
  reconnect: () => http.get<{ url: string }>("/connectors/shopify/reconnect"),
  claim: (body: { token: string }) => http.post<{ shop_domain: string }>("/connectors/shopify/claim", body),
  status: () => http.get<ShopifyStatus>("/connectors/shopify/status"),
  disconnect: () => http.post("/connectors/shopify/disconnect"),
  orders: (params?: ListParams & { cod_status?: string }) => http.list<ShopifyOrder>("/connectors/shopify/orders", params),
  abandonedCheckouts: (params?: ListParams & { status?: string }) => http.list<ShopifyCart>("/connectors/shopify/abandoned-checkouts", params),
  /** All time without dates. */
  stats: (range?: { from_date: string; to_date: string }) => http.get<ShopifyStats>("/connectors/shopify/stats", range),
  settings: () => http.get<ShopifySettings>("/connectors/shopify/settings"),
  updateSettings: (body: Partial<ShopifySettings>) => http.put<ShopifySettings>("/connectors/shopify/settings", body),
  templates: () => http.get<{ templates: TemplateStatusRow[] }>("/connectors/shopify/templates").then((r) => r?.templates ?? []),
  provisionTemplates: () => http.post<{ templates: TemplateStatusRow[]; errors: Record<string, string> }>("/connectors/shopify/templates/provision"),
  automationTemplates: () =>
    http.get<{ templates: AutomationTemplateRow[] }>("/connectors/shopify/automation-templates").then((r) => r?.templates ?? []),
  updateAutomationTemplates: (templates: AutomationTemplateRow[]) =>
    http.put<{ templates: AutomationTemplateRow[] }>("/connectors/shopify/automation-templates", { templates }),
  addon: () => http.get<ShopifyAddonState>("/connectors/shopify/addon"),
  verifyAddon: (addonId: string) => http.post<{ id: string; status: string }>("/connectors/shopify/addon/verify", { addon_id: addonId }),
  buyAddon: () => http.post<{ addon_id: string; confirmation_url: string }>("/connectors/shopify/addon"),
  cancelAddon: () => http.post<{ id: string; status: string }>("/connectors/shopify/addon/cancel"),
  products: () => http.get<ShopifyProducts>("/connectors/shopify/products"),
  copyProducts: () => http.post<ShopifyProducts>("/connectors/shopify/products/sync"),
  order: (id: string) => http.get<ShopifyOrderDetail>(`/connectors/shopify/orders/${id}`),
  fulfil: (id: string, body: FulfilBody) => http.post<ShopifyOrderDetail>(`/connectors/shopify/orders/${id}/fulfil`, body),
  orderSync: () => http.get<ShopifyOrderSync>("/connectors/shopify/orders/sync"),
  syncOrders: () => http.post<ShopifyOrderSync>("/connectors/shopify/orders/sync"),
}

// ─── All orders (every store in one list) ────────────────────────────────────

export const ALL_ORDER_SOURCES = ["own", "shopify", "woocommerce"] as const
export type OrderSource = (typeof ALL_ORDER_SOURCES)[number]

/** One row of `GET /orders/all`. Statuses are normalised across stores. */
export interface AnyOrder {
  id: string
  source: OrderSource
  number: string | null
  contact_id: string | null
  customer_name: string | null
  customer_phone: string | null
  email: string | null
  currency: string | null
  total: number | null
  /** paid | pending | refunded | voided */
  payment_status: string
  /** unfulfilled | partial | fulfilled */
  fulfillment_status: string
  /** open | completed | cancelled */
  status: string
  /** The status as the store gives it. */
  source_status: string | null
  item_count: number
  placed_at: string | null
  /** Own orders: whatsapp | manual. */
  channel?: string
  /** Shopify orders: can still be marked as fulfilled. */
  can_fulfil?: boolean
  is_cod?: boolean
}

export interface AllOrdersParams extends ListParams {
  source?: OrderSource
  payment_status?: string
  fulfillment_status?: string
  status?: string
  from_date?: string
  to_date?: string
}

export const allOrdersApi = {
  list: (params?: AllOrdersParams) => http.list<AnyOrder>("/orders/all", params),
}

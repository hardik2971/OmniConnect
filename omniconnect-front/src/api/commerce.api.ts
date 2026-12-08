import { http } from "@/lib/http"
import { crud } from "@/api/crud"
import type { ListParams } from "@/types/api"
import type { IntegrationStatus, Order, PaymentRequest, PaymentTransaction, Product } from "@/types/models"

export const productsApi = crud<Product>("/products")

export const ordersApi = {
  list: (params?: ListParams & { status?: string; payment_status?: string }) => http.list<Order>("/orders", params),
  export: (body?: Record<string, unknown>) => http.blob("/orders/export", undefined, "post", body ?? {}),
  setStatus: (id: string, status: string) => http.patch<Order>(`/orders/${id}/status`, { status }),
  paymentRequest: (id: string) => http.post(`/orders/${id}/payment-request`),
  refreshPayment: (id: string) => http.post(`/orders/${id}/refresh-payment`),
  refund: (id: string, body?: { amount?: number; reason?: string }) => http.post(`/orders/${id}/refund`, body),
  codCollected: (id: string) => http.post(`/orders/${id}/cod-collected`),
}

export const orderAutomationsApi = {
  settings: () => http.get<Record<string, unknown>>("/order-automations/settings"),
  updateSettings: (body: Record<string, unknown>) => http.put("/order-automations/settings", body),
  templates: () => http.get<{ key: string; name: string; status?: string; provisioned?: boolean }[]>("/order-automations/templates"),
  provisionTemplates: () => http.post("/order-automations/templates/provision"),
  automationTemplates: () => http.get<Record<string, unknown>>("/order-automations/automation-templates"),
  updateAutomationTemplates: (body: Record<string, unknown>) => http.put("/order-automations/automation-templates", body),
}

export const checkoutApi = {
  settings: () => http.get<Record<string, unknown>>("/checkout/settings"),
  updateSettings: (body: Record<string, unknown>) => http.put("/checkout/settings", body),
  addressFlow: () => http.get<{ provisioned: boolean; flow_id?: string | null; status?: string }>("/checkout/address-flow"),
  provisionAddressFlow: () => http.post("/checkout/address-flow/provision"),
}

/** Razorpay and Creem expose identical payment surfaces. */
export type PaymentProvider = "razorpay" | "creem"

export interface PaymentSummary {
  total_collected?: number
  pending_amount?: number
  requests_count?: number
  paid_count?: number
  refunded_amount?: number
  currency?: string
}

export function paymentsApi(provider: PaymentProvider) {
  const base = `/payments/${provider}`
  return {
    summary: () => http.get<PaymentSummary>(`${base}/summary`),
    requests: (params?: ListParams & { type?: "link" | "qr"; status?: string }) => http.list<PaymentRequest>(`${base}/requests`, params),
    request: (id: string) => http.get<PaymentRequest>(`${base}/requests/${id}`),
    qr: (id: string) => http.get<{ image_url?: string; qr_url?: string; data_url?: string }>(`${base}/requests/${id}/qr`),
    transactions: (params?: ListParams) => http.list<PaymentTransaction>(`${base}/transactions`, params),
    update: (id: string, body: Partial<PaymentRequest>) => http.patch<PaymentRequest>(`${base}/requests/${id}`, body),
    create: (body: { amount: number; currency?: string; description?: string; contact_id?: string; type?: "link" | "qr"; expires_at?: string }) =>
      http.post<PaymentRequest>(`${base}/requests`, body),
    send: (id: string) => http.post(`${base}/requests/${id}/send`),
    close: (id: string) => http.post(`${base}/requests/${id}/close`),
    refresh: (id: string) => http.post(`${base}/requests/${id}/refresh`),
    refund: (id: string, body?: { amount?: number }) => http.post(`${base}/transactions/${id}/refund`, body),
  }
}

export function paymentConnectionApi(provider: PaymentProvider) {
  const base = `/connectors/${provider}`
  return {
    status: () => http.get<IntegrationStatus>(`${base}/status`),
    setup: () => http.get<Record<string, unknown>>(`${base}/setup`),
    connect: (body: Record<string, string>) => http.post<IntegrationStatus>(`${base}/connect`, body),
    recheck: () => http.post<IntegrationStatus>(`${base}/recheck`),
    disconnect: () => http.post(`${base}/disconnect`),
  }
}

export interface ShopifyOrder {
  id: string
  name?: string
  order_number?: string
  customer_name?: string
  customer_phone?: string
  total_price: number | string
  currency?: string
  financial_status?: string
  fulfillment_status?: string | null
  created_at: string
}

export const shopifyApi = {
  connectUrl: (shop?: string) => http.get<{ url: string }>("/connectors/shopify/connect", { shop }),
  reconnect: () => http.get<{ url: string }>("/connectors/shopify/reconnect"),
  claim: (body: { token: string }) => http.post("/connectors/shopify/claim", body),
  status: () => http.get<IntegrationStatus>("/connectors/shopify/status"),
  disconnect: () => http.post("/connectors/shopify/disconnect"),
  orders: (params?: ListParams) => http.list<ShopifyOrder>("/connectors/shopify/orders", params),
  abandonedCheckouts: (params?: ListParams) =>
    http.list<{ id: string; customer_name?: string; phone?: string; total_price: number | string; currency?: string; recovered?: boolean; reminder_sent_at?: string | null; created_at: string }>(
      "/connectors/shopify/abandoned-checkouts",
      params,
    ),
  stats: () => http.get<Record<string, number>>("/connectors/shopify/stats"),
  settings: () => http.get<Record<string, unknown>>("/connectors/shopify/settings"),
  updateSettings: (body: Record<string, unknown>) => http.put("/connectors/shopify/settings", body),
  templates: () => http.get<{ key: string; name: string; status?: string }[]>("/connectors/shopify/templates"),
  provisionTemplates: () => http.post("/connectors/shopify/templates/provision"),
  automationTemplates: () => http.get<Record<string, unknown>>("/connectors/shopify/automation-templates"),
  updateAutomationTemplates: (body: Record<string, unknown>) => http.put("/connectors/shopify/automation-templates", body),
  addon: () => http.get<Record<string, unknown>>("/connectors/shopify/addon"),
  buyAddon: (body: Record<string, unknown>) => http.post<{ confirmation_url?: string }>("/connectors/shopify/addon", body),
  cancelAddon: () => http.post("/connectors/shopify/addon/cancel"),
}

export const catalogApi = {
  get: () => http.get<{ catalog_id?: string | null; name?: string | null; connected?: boolean }>("/settings/whatsapp-business-account/catalog"),
  products: (params?: ListParams) => http.list<Product>("/settings/whatsapp-business-account/catalog/products", params),
  sets: () => http.get<{ id: string; name: string; product_count?: number }[]>("/settings/whatsapp-business-account/catalog/sets"),
  connect: (body: { catalog_id: string }) => http.post("/settings/whatsapp-business-account/catalog/connect", body),
  disconnect: () => http.delete("/settings/whatsapp-business-account/catalog"),
}

import { http } from "@/lib/http"
import type { ListParams } from "@/types/api"
import type { Plan, Subscription } from "@/types/models"

export interface BillingDetails {
  company_name?: string
  email?: string
  tax_id?: string
  address_line1?: string
  address_line2?: string
  city?: string
  state?: string
  postal_code?: string
  country?: string
}

export interface Charge {
  id: string
  description?: string
  type?: string
  amount: number
  currency?: string
  status?: string
  created_at: string
}

export interface SubscriptionPayment {
  id: string
  amount: number
  currency?: string
  status: string
  plan_name?: string
  invoice_number?: string
  paid_at?: string | null
  created_at: string
}

export const billingApi = {
  details: () => http.get<BillingDetails>("/billing/details"),
  updateDetails: (body: BillingDetails) => http.put<BillingDetails>("/billing/details", body),
  charges: (params?: ListParams) => http.list<Charge>("/billing/charges", params),
}

export const subscriptionsApi = {
  plans: () => http.get<Plan[]>("/subscriptions/plans"),
  access: () => http.get<{ has_access: boolean; reason?: string; trial_ends_at?: string | null }>("/subscriptions/access"),
  entitlements: () => http.get<Record<string, number | boolean | null>>("/subscriptions/entitlements"),
  current: () => http.get<Subscription | null>("/subscriptions/current"),
  usage: () => http.get<Record<string, { used: number; limit: number | null }>>("/subscriptions/usage"),
  paymentMethod: () => http.get<{ brand?: string; last4?: string; exp_month?: number; exp_year?: number; type?: string } | null>("/subscriptions/payment-method"),
  payments: (params?: ListParams) => http.list<SubscriptionPayment>("/subscriptions/payments", params),
  subscribe: (body: { plan_id: string; billing_cycle: "monthly" | "yearly" }) =>
    http.post<{ checkout_url?: string; subscription?: Subscription }>("/subscriptions", body),
  change: (body: { plan_id: string; billing_cycle: "monthly" | "yearly" }) =>
    http.post<{ checkout_url?: string; subscription?: Subscription }>("/subscriptions/change", body),
  cancelChange: () => http.post("/subscriptions/change/cancel"),
  cancel: (body?: { reason?: string }) => http.post("/subscriptions/cancel", body),
  portal: () => http.get<{ url: string }>("/subscriptions/creem-portal"),
  invoiceUrl: (paymentId: string) => http.get<{ url: string }>(`/subscriptions/payments/${paymentId}/invoice-url`),
  verifyPayment: (body: Record<string, string>) => http.post<Subscription>("/subscriptions/verify-payment", body),
  verifyCreem: (body: Record<string, string>) => http.post<Subscription>("/subscriptions/verify-creem-payment", body),
}

import { subscriptionsApi, type CheckoutResult } from "@/api/billing.api"
import { translate } from "@/lib/i18n"

interface RazorpayResponse {
  razorpay_payment_id: string
  razorpay_subscription_id: string
  razorpay_signature: string
}

type RazorpayCtor = new (opts: Record<string, unknown>) => { open: () => void; on: (ev: string, cb: (r: unknown) => void) => void }

const SCRIPT = "https://checkout.razorpay.com/v1/checkout.js"

function loadRazorpay(): Promise<RazorpayCtor | null> {
  const w = window as unknown as { Razorpay?: RazorpayCtor }
  if (w.Razorpay) return Promise.resolve(w.Razorpay)
  return new Promise((resolve) => {
    const s = document.createElement("script")
    s.src = SCRIPT
    s.async = true
    s.onload = () => resolve(w.Razorpay ?? null)
    s.onerror = () => resolve(null)
    document.body.appendChild(s)
  })
}

/**
 * Sends the customer to pay for a new subscription.
 * Razorpay: opens Checkout for the subscription and verifies the signature on success (falls back
 * to the hosted subscription link when Checkout can't load). Creem: goes to the hosted checkout,
 * which returns to /billing/callback.
 * Resolves `"paid"` when the payment was verified here, `"redirected"` when the page navigates away,
 * `"dismissed"` when the customer closed Checkout, and `"none"` when there was nothing to pay.
 */
export async function startCheckout(res: CheckoutResult, prefill?: { email?: string | null; name?: string | null }): Promise<"paid" | "redirected" | "dismissed" | "none"> {
  const subId = res.subscription?.razorpay_subscription_id
  if (res.razorpay_key_id && subId) {
    const Razorpay = await loadRazorpay()
    if (Razorpay) {
      return new Promise((resolve, reject) => {
        const rzp = new Razorpay({
          key: res.razorpay_key_id,
          subscription_id: subId,
          name: "OmniConnect",
          description: translate("Subscription"),
          prefill: { email: prefill?.email ?? undefined, name: prefill?.name ?? undefined },
          handler: (r: RazorpayResponse) => {
            subscriptionsApi
              .verifyPayment({ razorpay_payment_id: r.razorpay_payment_id, razorpay_subscription_id: r.razorpay_subscription_id, razorpay_signature: r.razorpay_signature })
              .then(() => resolve("paid"), reject)
          },
          modal: { ondismiss: () => resolve("dismissed") },
        })
        rzp.open()
      })
    }
  }
  if (res.short_url) {
    window.location.assign(res.short_url)
    return "redirected"
  }
  return "none"
}

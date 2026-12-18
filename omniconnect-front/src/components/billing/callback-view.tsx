"use client"

import { useEffect, useRef, useState } from "react"
import Link from "next/link"
import { useRouter, useSearchParams } from "next/navigation"
import { useQueryClient } from "@tanstack/react-query"
import { motion } from "framer-motion"
import { CheckCircle2, Loader2, XCircle } from "lucide-react"
import { buttonClass } from "@/components/ui/button"
import { subscriptionsApi } from "@/api/billing.api"
import { errorMessage } from "@/lib/http"
import { T, useT } from "@/lib/i18n"

/** Landing page after the payment provider's checkout. Verifies, then returns to the plan page. */
export function BillingCallbackView() {
  const params = useSearchParams()
  const router = useRouter()
  const qc = useQueryClient()
  const [state, setState] = useState<{ kind: "verifying" | "ok" | "failed"; message?: string }>({ kind: "verifying" })
  const ran = useRef(false)
  const t = useT()

  useEffect(() => {
    if (ran.current) return
    ran.current = true
    const body = Object.fromEntries(params.entries())
    // Creem returns ?checkout_id&order_id&customer_id&subscription_id&product_id&request_id&signature,
    // Razorpay ?razorpay_payment_id&razorpay_subscription_id&razorpay_signature, the Shopify add-on ?shopify_addon_id.
    const verify: () => Promise<unknown> = body.shopify_addon_id
      ? () => subscriptionsApi.verifyShopifyAddon(body.shopify_addon_id)
      : body.razorpay_payment_id
        ? () => subscriptionsApi.verifyPayment(body)
        : body.subscription_id || body.checkout_id || body.request_id
          ? () => subscriptionsApi.verifyCreem(body)
          : () => Promise.reject(new Error("This page was opened without payment details."))
    verify()
      .then(() => {
        qc.invalidateQueries({ queryKey: ["subscription"] })
        setState({ kind: "ok" })
        setTimeout(() => router.replace("/billing/your-plan"), 1800)
      })
      .catch((e) => setState({ kind: "failed", message: errorMessage(e) }))
  }, [params, qc, router])

  return (
    <div className="flex min-h-[60vh] flex-col items-center justify-center gap-4 text-center">
      <motion.div key={state.kind} initial={{ scale: 0.6, opacity: 0 }} animate={{ scale: 1, opacity: 1 }} transition={{ type: "spring", stiffness: 300, damping: 18 }}>
        {state.kind === "verifying" ? (
          <Loader2 className="size-12 animate-spin text-primary" />
        ) : state.kind === "ok" ? (
          <CheckCircle2 className="size-14 text-success" />
        ) : (
          <XCircle className="size-14 text-danger" />
        )}
      </motion.div>
      <div>
        <h1 className="text-2xl font-semibold">
          {t(state.kind === "verifying" ? "Confirming your payment" : state.kind === "ok" ? "Payment confirmed" : "We couldn't confirm the payment")}
        </h1>
        <p className="mt-1 max-w-md text-sm text-muted">
          {state.kind === "verifying"
            ? t("This takes a few seconds. Keep this tab open.")
            : state.kind === "ok"
              ? t("Your plan is active. Taking you to your billing overview.")
              : `${t(state.message ?? "")} ${t("If you were charged, it will show up shortly; contact support if it doesn't.")}`}
        </p>
      </div>
      {state.kind === "failed" && (
        <Link href="/billing/your-plan" className={buttonClass("outline")}>
          <T>Back to billing</T>
        </Link>
      )}
    </div>
  )
}

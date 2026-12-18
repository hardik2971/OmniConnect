"use client"

import { useQuery, useQueryClient } from "@tanstack/react-query"
import { motion } from "framer-motion"
import { CheckCircle2, Clock, Loader2, XCircle } from "lucide-react"
import { useSearchParams } from "next/navigation"
import { Button } from "@/components/ui/button"
import { publicPaymentApi, type PaymentProvider, type PublicPaymentStatus } from "@/api/commerce.api"
import { errorMessage } from "@/lib/http"
import { formatCurrency, formatDate } from "@/lib/utils"
import { useT } from "@/lib/i18n"

type Result = PublicPaymentStatus["result"]

const POLL_MS = 3000
/** About 30 seconds of re-checks while the provider's webhook catches up. */
const MAX_POLLS = 10
const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i

const COPY: Record<Result, { title: string; body: string }> = {
  paid: { title: "Payment received", body: "Thank you. Your payment went through and the seller has been notified. You can close this page and return to WhatsApp." },
  pending: {
    title: "Confirming your payment",
    body: "We're waiting for the payment provider to confirm it. If money left your account it will be matched automatically. You can close this page; the seller will confirm on WhatsApp.",
  },
  failed: { title: "Payment not completed", body: "This payment request has expired or was cancelled, so no payment was recorded. Ask the seller on WhatsApp for a new link." },
}

/** The redirect's own claim (Creem ?status=, Razorpay ?razorpay_payment_link_status=), used only when there is no request to look up. */
function hintFrom(params: URLSearchParams): Result {
  const raw = (params.get("status") ?? params.get("razorpay_payment_link_status") ?? "").toLowerCase()
  if (raw === "paid") return "paid"
  if (["failed", "cancelled", "expired"].includes(raw)) return "failed"
  return "pending"
}

export function PaymentCompleteView() {
  const t = useT()
  const params = useSearchParams()
  const provider: PaymentProvider = params.get("provider") === "razorpay" ? "razorpay" : "creem"
  const requestId = params.get("request") ?? ""
  const canLookUp = UUID.test(requestId)

  const qc = useQueryClient()
  const queryKey = ["pay", "complete", provider, requestId]
  const q = useQuery({
    queryKey,
    queryFn: () => publicPaymentApi.status(provider, requestId),
    enabled: canLookUp,
    retry: 1,
    refetchInterval: (query) => (query.state.data?.result === "pending" && query.state.dataUpdateCount < MAX_POLLS ? POLL_MS : false),
  })

  const data = q.data
  const result: Result = data?.result ?? hintFrom(params)
  const checking = canLookUp && (q.isLoading || (result === "pending" && (qc.getQueryState(queryKey)?.dataUpdateCount ?? 0) < MAX_POLLS))
  const copy = COPY[result]

  return (
    <motion.div
      initial={{ opacity: 0, y: 12 }}
      animate={{ opacity: 1, y: 0 }}
      className="w-full max-w-md rounded-2xl border border-border bg-surface p-8 text-center shadow-float"
      role="status"
      aria-live="polite"
    >
      <motion.div key={canLookUp && q.isLoading ? "loading" : result} initial={{ scale: 0.6, opacity: 0 }} animate={{ scale: 1, opacity: 1 }} className="mb-4 flex justify-center">
        {canLookUp && q.isLoading ? (
          <Loader2 className="size-12 animate-spin text-primary" />
        ) : result === "paid" ? (
          <CheckCircle2 className="size-14 text-success" />
        ) : result === "failed" ? (
          <XCircle className="size-14 text-danger" />
        ) : (
          <Clock className="size-14 text-warning" />
        )}
      </motion.div>
      <h1 className="text-xl font-semibold">{canLookUp && q.isLoading ? t("Checking your payment") : t(copy.title)}</h1>
      {data?.merchant && <p className="mt-1 text-sm text-muted">{t("to {merchant}", { merchant: data.merchant })}</p>}

      {data && (data.amount !== null || data.description) && (
        <dl className="mx-auto mt-5 max-w-xs space-y-1.5 rounded-xl bg-surface-2/60 p-4 text-left text-sm">
          {data.amount !== null && (
            <div className="flex justify-between gap-4">
              <dt className="text-muted">{t("Amount")}</dt>
              <dd className="font-medium tabular-nums">{formatCurrency(data.amount, (data.currency || "USD").toUpperCase())}</dd>
            </div>
          )}
          {data.description && (
            <div className="flex justify-between gap-4">
              <dt className="text-muted">{t("For")}</dt>
              <dd className="truncate text-right">{data.description}</dd>
            </div>
          )}
          {data.paid_at && (
            <div className="flex justify-between gap-4">
              <dt className="text-muted">{t("Paid")}</dt>
              <dd>{formatDate(data.paid_at, true)}</dd>
            </div>
          )}
        </dl>
      )}

      {!(canLookUp && q.isLoading) && <p className="mt-5 text-sm text-muted">{t(copy.body)}</p>}
      {checking && !q.isLoading && (
        <p className="mt-3 flex items-center justify-center gap-2 text-xs text-muted">
          <Loader2 className="size-3.5 animate-spin" /> {t("Checking again…")}
        </p>
      )}
      {q.error && (
        <div className="mt-4 space-y-2">
          <p className="text-xs text-muted">{t(errorMessage(q.error, "We couldn't look this payment up right now."))}</p>
          <Button size="sm" variant="outline" onClick={() => q.refetch()}>
            Try again
          </Button>
        </div>
      )}
      {result === "pending" && !checking && canLookUp && !q.error && (
        <Button size="sm" variant="outline" className="mt-4" onClick={() => q.refetch()} loading={q.isFetching}>
          Check again
        </Button>
      )}
    </motion.div>
  )
}

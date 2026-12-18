"use client"

import { useEffect, useRef, useState } from "react"
import Link from "next/link"
import { useSearchParams } from "next/navigation"
import { useQueryClient } from "@tanstack/react-query"
import { motion } from "framer-motion"
import { CheckCircle2, Loader2, XCircle } from "lucide-react"
import { buttonClass } from "@/components/ui/button"
import { shopifyApi } from "@/api/commerce.api"
import { ApiError, errorMessage } from "@/lib/http"
import { T, translate, useT } from "@/lib/i18n"

type State = { kind: "claiming" } | { kind: "ok"; shop: string } | { kind: "failed"; message: string }

/**
 * Where Shopify sends the merchant after approving the app (`/shopify/finish?shop=&token=`, or
 * `?error=1`). Claims the one-time token for the current business with `POST /connectors/shopify/claim`.
 */
export function ShopifyFinishView() {
  const t = useT()
  const params = useSearchParams()
  const qc = useQueryClient()
  const token = params.get("token")
  const shopParam = params.get("shop")
  const failedUpstream = params.get("error") !== null || !token
  const [state, setState] = useState<State>(
    failedUpstream
      ? { kind: "failed", message: "Shopify didn't finish connecting your store. The approval was cancelled or the link expired." }
      : { kind: "claiming" },
  )
  const ran = useRef(false)

  useEffect(() => {
    if (failedUpstream || ran.current) return
    ran.current = true
    shopifyApi
      .claim({ token: token! })
      .then((r) => {
        qc.invalidateQueries({ queryKey: ["shopify"] })
        setState({ kind: "ok", shop: r?.shop_domain ?? shopParam ?? translate("your store") })
      })
      .catch((e) =>
        setState({
          kind: "failed",
          message: e instanceof ApiError && e.status === 403 ? "Only the account owner or an administrator can connect a Shopify store." : errorMessage(e),
        }),
      )
  }, [failedUpstream, token, shopParam, qc])

  return (
    <div className="flex min-h-[60vh] flex-col items-center justify-center gap-4 text-center">
      <motion.div key={state.kind} initial={{ scale: 0.6, opacity: 0 }} animate={{ scale: 1, opacity: 1 }} transition={{ type: "spring", stiffness: 300, damping: 18 }}>
        {state.kind === "claiming" ? (
          <Loader2 className="size-12 animate-spin text-primary" />
        ) : state.kind === "ok" ? (
          <CheckCircle2 className="size-14 text-success" />
        ) : (
          <XCircle className="size-14 text-danger" />
        )}
      </motion.div>
      <div>
        <h1 className="text-2xl font-semibold">
          {t(state.kind === "claiming" ? "Connecting your Shopify store" : state.kind === "ok" ? "Shopify store connected" : "We couldn't connect your store")}
        </h1>
        <p className="mt-1 max-w-md text-sm text-muted">
          {state.kind === "claiming"
            ? t("This takes a few seconds. Keep this tab open.")
            : state.kind === "ok"
              ? t("{shop} is linked to this workspace. Orders sync automatically and the WhatsApp templates are being created.", { shop: state.shop })
              : `${t(state.message)} ${t("Try connecting again.")}`}
        </p>
      </div>
      {state.kind !== "claiming" && (
        <div className="flex gap-2">
          {state.kind === "ok" ? (
            <>
              <Link href="/commerce/shopify" className={buttonClass("primary")}>
                <T>Set up store automations</T>
              </Link>
              <Link href="/commerce/shopify-orders" className={buttonClass("outline")}>
                <T>View orders</T>
              </Link>
            </>
          ) : (
            <Link href="/commerce/shopify" className={buttonClass("outline")}>
              <T>Back to Shopify</T>
            </Link>
          )}
        </div>
      )}
    </div>
  )
}

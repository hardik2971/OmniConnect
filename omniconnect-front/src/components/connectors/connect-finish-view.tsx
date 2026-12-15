"use client"

import { useEffect, useRef, useState } from "react"
import Link from "next/link"
import { useRouter, useSearchParams } from "next/navigation"
import { useQueryClient } from "@tanstack/react-query"
import { Loader2, XCircle } from "lucide-react"
import { toast } from "sonner"
import { accountsApi, type AccountProvider } from "@/api/channels.api"
import { buttonClass } from "@/components/ui/button"
import { RETURN_KEY } from "@/hooks/use-connected-account"
import { errorMessage } from "@/lib/http"
import { translate, useT } from "@/lib/i18n"

const PROVIDERS: Record<string, { provider: AccountProvider; home: string }> = {
  meta: { provider: "meta", home: "/settings/channels" },
  "google-calendar": { provider: "google_calendar", home: "/connectors/integrations" },
  salesforce: { provider: "salesforce", home: "/connectors/integrations" },
  zoho: { provider: "zoho", home: "/connectors/integrations" },
}

/** Only a page of this app, whatever is in the storage. */
function returnTo(home: string): string {
  try {
    const v = sessionStorage.getItem(RETURN_KEY)
    sessionStorage.removeItem(RETURN_KEY)
    if (v && /^\/(?!\/)/.test(v)) return v
  } catch {
    /* private window */
  }
  return home
}

/** Where Facebook, Google, Salesforce and Zoho send people back to after signing in there. */
export function ConnectFinishView({ slug }: { slug: string }) {
  const t = useT()
  const params = useSearchParams()
  const router = useRouter()
  const qc = useQueryClient()
  const target = PROVIDERS[slug]
  const code = params.get("code")
  const state = params.get("state")
  const [error, setError] = useState<string | null>(
    !target ? "This link doesn't belong to anything we can connect." : !code || !state ? "The sign-in was cancelled or didn't finish." : null,
  )
  const ran = useRef(false)

  useEffect(() => {
    if (!target || !code || !state || ran.current) return
    ran.current = true
    accountsApi
      .finish(target.provider, { code, state, server: params.get("accounts-server") ?? undefined })
      .then((a) => {
        for (const k of ["connected-accounts", "channels", "ads", "social-posts"]) qc.invalidateQueries({ queryKey: [k] })
        toast.success(translate("{name} connected", { name: a.label }))
        router.replace(returnTo(target.home))
      })
      .catch((e) => setError(errorMessage(e)))
  }, [target, code, state, params, qc, router])

  return (
    <div className="flex min-h-[60vh] flex-col items-center justify-center gap-4 text-center">
      {error ? <XCircle className="size-14 text-danger" /> : <Loader2 className="size-12 animate-spin text-primary" />}
      <div role={error ? "alert" : "status"}>
        <h1 className="text-2xl font-semibold">{t(error ? "The account isn't connected" : "Connecting your account")}</h1>
        <p className="mt-1 max-w-md text-sm text-muted">{t(error ?? "This takes a few seconds. Keep this tab open.")}</p>
      </div>
      {error && (
        <Link href={target?.home ?? "/connectors/integrations"} className={buttonClass("outline")}>
          {t("Go back and try again")}
        </Link>
      )}
    </div>
  )
}

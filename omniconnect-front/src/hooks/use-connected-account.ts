"use client"

import { useState } from "react"
import { usePathname } from "next/navigation"
import { useQuery } from "@tanstack/react-query"
import { toast } from "sonner"
import { accountsApi, type AccountProvider } from "@/api/channels.api"
import { useMutate } from "@/hooks/use-mutate"
import { errorMessage } from "@/lib/http"
import { translate } from "@/lib/i18n"

/** Where the person was when they left to sign in; `/connect/<provider>` brings them back there. */
export const RETURN_KEY = "omniconnect-connect-return"

/** One outside account (Meta, Google Calendar, Salesforce, Zoho): its state, and signing in and out. */
export function useConnectedAccount(provider: AccountProvider) {
  const pathname = usePathname()
  const [leaving, setLeaving] = useState(false)
  const q = useQuery({
    queryKey: ["connected-accounts"],
    queryFn: accountsApi.list,
    refetchInterval: (s) => (s.state.data?.some((a) => a.sync?.status === "running") ? 4000 : false),
  })
  const signIn = async () => {
    setLeaving(true)
    try {
      const { url } = await accountsApi.start(provider)
      try {
        sessionStorage.setItem(RETURN_KEY, pathname)
      } catch {
        /* the default page is used */
      }
      window.location.assign(url)
    } catch (e) {
      toast.error(translate(errorMessage(e)))
      setLeaving(false)
    }
  }
  const signOut = useMutate(() => accountsApi.disconnect(provider), { success: "Disconnected", invalidate: [["connected-accounts"], ["channels"], ["ads"]] })
  return { query: q, account: q.data?.find((a) => a.provider === provider), signIn, leaving, signOut }
}

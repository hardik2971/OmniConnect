"use client"

import { useSearchParams } from "next/navigation"
import { useQuery, useQueryClient } from "@tanstack/react-query"
import { motion } from "framer-motion"
import { MailCheck, MailX } from "lucide-react"
import { emailUnsubscribeApi } from "@/api/campaigns.api"
import { Button } from "@/components/ui/button"
import { Skeleton } from "@/components/ui/skeleton"
import { EmptyState, ErrorState } from "@/components/shared/states"
import { useMutate } from "@/hooks/use-mutate"
import { ApiError } from "@/lib/http"
import { T, useT } from "@/lib/i18n"

/** Public page of the unsubscribe link in campaign mail (`/unsubscribe?token=…`): asks once, then confirms. */
export function UnsubscribeView() {
  const token = useSearchParams().get("token") ?? ""
  const t = useT()
  const qc = useQueryClient()
  const key = ["email-unsubscribe", token]
  const status = useQuery({ queryKey: key, queryFn: () => emailUnsubscribeApi.status(token), enabled: !!token, retry: false })
  const confirm = useMutate(() => emailUnsubscribeApi.unsubscribe(token), { onSuccess: (d) => qc.setQueryData(key, d) })

  if (!token || (status.error instanceof ApiError && status.error.status === 404))
    return <EmptyState icon={<MailX />} title="This unsubscribe link isn't valid" description="It may have been copied only in part. Open the link from the email again." />
  if (status.error) return <ErrorState error={status.error} onRetry={() => status.refetch()} />
  if (!status.data) return <Skeleton className="h-56 w-full max-w-md rounded-[var(--radius-xl)]" />

  const { business_name: business, unsubscribed } = status.data
  return (
    <motion.div initial={{ opacity: 0, y: 10 }} animate={{ opacity: 1, y: 0 }} className="w-full max-w-md rounded-[var(--radius-xl)] border border-border bg-surface p-6 text-center shadow-lift">
      <span className="mx-auto flex size-11 items-center justify-center rounded-2xl bg-primary-soft text-primary [&_svg]:size-5">{unsubscribed ? <MailCheck /> : <MailX />}</span>
      {unsubscribed ? (
        <>
          <h1 className="mt-4 text-xl font-semibold"><T>You&apos;re unsubscribed</T></h1>
          <p className="mt-2 text-sm text-muted">{t("{business} won't send you marketing email anymore. Replies to your own messages still reach you.", { business })}</p>
        </>
      ) : (
        <>
          <h1 className="mt-4 text-xl font-semibold">{t("Unsubscribe from {business}?", { business })}</h1>
          <p className="mt-2 text-sm text-muted">{t("You'll stop getting marketing email from {business}.", { business })}</p>
          <Button className="mt-5" loading={confirm.isPending} onClick={() => confirm.mutate(undefined)}>
            Unsubscribe
          </Button>
        </>
      )}
    </motion.div>
  )
}

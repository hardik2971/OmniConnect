"use client"

import Link from "next/link"
import { useQuery } from "@tanstack/react-query"
import { PlugZap } from "lucide-react"
import { http } from "@/lib/http"
import { buttonClass } from "@/components/ui/button"
import { T, useT } from "@/lib/i18n"
import { cn } from "@/lib/utils"

/** Whether a WhatsApp number is connected (cached status: no live call to Meta). `undefined` while loading. */
export function useWhatsAppConnected(): boolean | undefined {
  const q = useQuery({
    queryKey: ["channel", "status", "cached"],
    queryFn: () => http.get<{ connected: boolean }>("/settings/whatsapp-business-account/channel-status", { cached: 1 }),
    staleTime: 60_000,
  })
  return q.data ? !!q.data.connected : undefined
}

/** Notice shown wherever an action needs a connected WhatsApp number. */
export function ConnectWhatsAppNotice({ children, className }: { children?: React.ReactNode; className?: string }) {
  const t = useT()
  return (
    <div role="status" className={cn("flex flex-wrap items-center gap-3 rounded-xl border border-warning/30 bg-warning-soft p-4 text-sm", className)}>
      <PlugZap className="size-5 shrink-0 text-warning" aria-hidden />
      <p className="min-w-0 flex-1">
        <span className="font-medium"><T>No WhatsApp number is connected.</T></span>{" "}
        {typeof children === "string" ? t(children) : (children ?? t("Templates are saved as drafts until you connect one; then you can submit them to Meta for review."))}
      </p>
      <Link href="/settings/channel" className={buttonClass("outline", "sm")}>
        <T>Open Settings › WhatsApp channel</T>
      </Link>
    </div>
  )
}

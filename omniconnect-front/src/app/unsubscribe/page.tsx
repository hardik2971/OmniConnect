import { Suspense } from "react"
import type { Metadata } from "next"
import { UnsubscribeView } from "@/components/campaigns/unsubscribe-view"

export const metadata: Metadata = { title: "Unsubscribe", robots: { index: false, follow: false } }

/** Public: the unsubscribe link in campaign mail (`/unsubscribe?token=…`). */
export default function Page() {
  return (
    <main className="flex min-h-dvh items-center justify-center bg-surface-2/40 px-4 py-12">
      <Suspense>
        <UnsubscribeView />
      </Suspense>
    </main>
  )
}

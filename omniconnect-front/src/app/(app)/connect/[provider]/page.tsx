import type { Metadata } from "next"
import { Suspense } from "react"
import { ConnectFinishView } from "@/components/connectors/connect-finish-view"

export const metadata: Metadata = { title: "Connect an account" }

export default async function Page({ params }: { params: Promise<{ provider: string }> }) {
  const { provider } = await params
  return (
    <Suspense>
      <ConnectFinishView slug={provider} />
    </Suspense>
  )
}

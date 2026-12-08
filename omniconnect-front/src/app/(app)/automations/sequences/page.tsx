import type { Metadata } from "next"
import { DripView } from "@/components/automations/drip-view"

export const metadata: Metadata = { title: "Sequences" }

export default function Page() {
  return <DripView kind="sequence" />
}

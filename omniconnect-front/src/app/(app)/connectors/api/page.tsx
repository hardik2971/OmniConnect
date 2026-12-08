import type { Metadata } from "next"
import { ApiAccessView } from "@/components/connectors/api-view"

export const metadata: Metadata = { title: "API access" }

export default function Page() {
  return <ApiAccessView />
}

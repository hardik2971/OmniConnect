import type { Metadata } from "next"
import { CannedResponsesView } from "@/components/settings/simple-resources"

export const metadata: Metadata = { title: "Canned responses" }

export default function Page() {
  return <CannedResponsesView />
}

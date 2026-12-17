import type { Metadata } from "next"
import { AiProvidersView } from "@/components/settings/ai-providers-view"

export const metadata: Metadata = { title: "AI providers" }

export default function Page() {
  return <AiProvidersView />
}

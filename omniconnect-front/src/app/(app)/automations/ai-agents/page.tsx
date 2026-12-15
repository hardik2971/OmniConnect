import type { Metadata } from "next"
import { AiBotsView } from "@/components/ai/ai-bots-view"

export const metadata: Metadata = { title: "AI agents" }

export default function Page() {
  return <AiBotsView />
}

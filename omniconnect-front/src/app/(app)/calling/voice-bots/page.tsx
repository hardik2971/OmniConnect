import type { Metadata } from "next"
import { VoiceBotsView } from "@/components/calling/voice-bots-view"

export const metadata: Metadata = { title: "Voice bots" }

export default function Page() {
  return <VoiceBotsView />
}

import type { Metadata } from "next"
import { ChatbotsView } from "@/components/automations/chatbots-view"

export const metadata: Metadata = { title: "Chatbots" }

export default function Page() {
  return <ChatbotsView />
}

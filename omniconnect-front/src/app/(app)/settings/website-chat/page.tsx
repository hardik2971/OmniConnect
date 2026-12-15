import type { Metadata } from "next"
import { WebsiteChatView } from "@/components/settings/website-chat-view"

export const metadata: Metadata = { title: "Website chat" }

export default function Page() {
  return <WebsiteChatView />
}

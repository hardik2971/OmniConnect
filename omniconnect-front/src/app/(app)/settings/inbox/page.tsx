import type { Metadata } from "next"
import { InboxSettingsView } from "@/components/settings/inbox-settings-view"

export const metadata: Metadata = { title: "Inbox & chatbot" }

export default function Page() {
  return <InboxSettingsView />
}

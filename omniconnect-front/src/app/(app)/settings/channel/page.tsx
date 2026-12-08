import type { Metadata } from "next"
import { ChannelView } from "@/components/settings/channel-view"

export const metadata: Metadata = { title: "WhatsApp channel" }

export default function Page() {
  return <ChannelView />
}

import type { Metadata } from "next"
import { ChannelsView } from "@/components/settings/channels-view"

export const metadata: Metadata = { title: "Channels" }

export default function Page() {
  return <ChannelsView />
}

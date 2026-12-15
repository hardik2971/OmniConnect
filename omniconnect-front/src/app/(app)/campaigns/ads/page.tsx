import type { Metadata } from "next"
import { AdsView } from "@/components/ads/ads-view"

export const metadata: Metadata = { title: "Meta ads" }

export default function Page() {
  return <AdsView />
}

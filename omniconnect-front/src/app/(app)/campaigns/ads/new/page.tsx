import type { Metadata } from "next"
import { NewAdView } from "@/components/ads/new-ad-view"

export const metadata: Metadata = { title: "New ad campaign" }

export default function Page() {
  return <NewAdView />
}

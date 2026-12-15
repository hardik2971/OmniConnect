import type { Metadata } from "next"
import { SocialPostsView } from "@/components/ads/social-posts-view"

export const metadata: Metadata = { title: "Social posts" }

export default function Page() {
  return <SocialPostsView />
}

import type { Metadata } from "next"
import { CommentDmView } from "@/components/automations/comment-dm-view"

export const metadata: Metadata = { title: "Comment to DM" }

export default function Page() {
  return <CommentDmView />
}

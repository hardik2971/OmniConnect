import type { Metadata } from "next"
import { Suspense } from "react"
import { CommentRuleEditor } from "@/components/automations/comment-rule-editor"

export const metadata: Metadata = { title: "Comment rule" }

export default function Page() {
  return (
    <Suspense>
      <CommentRuleEditor />
    </Suspense>
  )
}

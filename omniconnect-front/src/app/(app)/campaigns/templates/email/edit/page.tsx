import { Suspense } from "react"
import type { Metadata } from "next"
import { EmailTemplateEditor } from "@/components/templates/email-template-editor"

export const metadata: Metadata = { title: "Email template" }

export default function Page() {
  return (
    <Suspense>
      <EmailTemplateEditor />
    </Suspense>
  )
}

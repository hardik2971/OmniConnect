import { Suspense } from "react"
import type { Metadata } from "next"
import { TemplateEditorView } from "@/components/templates/template-editor"

export const metadata: Metadata = { title: "Template editor" }

export default function Page() {
  return (
    <Suspense>
      <TemplateEditorView />
    </Suspense>
  )
}

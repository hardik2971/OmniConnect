import type { Metadata } from "next"
import { TemplateLibraryView } from "@/components/templates/template-library-view"

export const metadata: Metadata = { title: "Template library" }

export default function Page() {
  return <TemplateLibraryView />
}

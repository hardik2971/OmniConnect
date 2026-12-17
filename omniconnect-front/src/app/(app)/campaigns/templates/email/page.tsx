import type { Metadata } from "next"
import { EmailTemplatesView } from "@/components/templates/email-templates-view"

export const metadata: Metadata = { title: "Email templates" }

export default function Page() {
  return <EmailTemplatesView />
}

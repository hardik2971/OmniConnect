import type { Metadata } from "next"
import { YourTemplatesView } from "@/components/templates/your-templates-view"

export const metadata: Metadata = { title: "Your templates" }

export default function Page() {
  return <YourTemplatesView />
}

import type { Metadata } from "next"
import { KnowledgeBaseView } from "@/components/knowledge-base/knowledge-base-view"

export const metadata: Metadata = { title: "Knowledge base" }

export default function Page() {
  return <KnowledgeBaseView />
}

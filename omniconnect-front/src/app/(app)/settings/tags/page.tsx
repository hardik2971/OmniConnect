import type { Metadata } from "next"
import { TagsView } from "@/components/settings/simple-resources"

export const metadata: Metadata = { title: "Tags" }

export default function Page() {
  return <TagsView />
}

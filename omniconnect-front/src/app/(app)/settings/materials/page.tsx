import type { Metadata } from "next"
import { MaterialsView } from "@/components/settings/materials-view"

export const metadata: Metadata = { title: "Materials" }

export default function Page() {
  return <MaterialsView />
}

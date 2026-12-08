import type { Metadata } from "next"
import { BackupsView } from "@/components/settings/backups-view"

export const metadata: Metadata = { title: "Backups" }

export default function Page() {
  return <BackupsView />
}

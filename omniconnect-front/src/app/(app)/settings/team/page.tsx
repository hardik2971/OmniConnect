import type { Metadata } from "next"
import { TeamView } from "@/components/settings/team-view"

export const metadata: Metadata = { title: "Members" }

export default function Page() {
  return <TeamView />
}

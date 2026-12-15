import { Suspense } from "react"
import type { Metadata } from "next"
import { WorkspaceView } from "@/components/settings/workspace-view"

export const metadata: Metadata = { title: "Workspace" }

export default function Page() {
  return (
    <Suspense>
      <WorkspaceView />
    </Suspense>
  )
}

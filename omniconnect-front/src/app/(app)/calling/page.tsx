import type { Metadata } from "next"
import { CallingView } from "@/components/calling/calling-view"

export const metadata: Metadata = { title: "Calls" }

export default function Page() {
  return <CallingView />
}

import type { Metadata } from "next"
import { PhoneLinesView } from "@/components/calling/phone-lines-view"

export const metadata: Metadata = { title: "Phone numbers" }

export default function Page() {
  return <PhoneLinesView />
}

import { Suspense } from "react"
import type { Metadata } from "next"
import { ContactDetailsView } from "@/components/contacts/contact-details-view"

export const metadata: Metadata = { title: "Contact" }

export default function Page() {
  return (
    <Suspense>
      <ContactDetailsView />
    </Suspense>
  )
}

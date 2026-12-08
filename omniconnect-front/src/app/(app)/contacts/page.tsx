import { Suspense } from "react"
import type { Metadata } from "next"
import { ContactsView } from "@/components/contacts/contacts-view"

export const metadata: Metadata = { title: "Contacts" }

export default function Page() {
  return (
    <Suspense>
      <ContactsView />
    </Suspense>
  )
}

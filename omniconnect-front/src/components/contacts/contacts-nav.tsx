import { SubNav } from "@/components/shared/sub-nav"

export function ContactsNav() {
  return (
    <SubNav
      items={[
        { label: "All contacts", href: "/contacts" },
        { label: "Ad leads", href: "/contacts/leads" },
        { label: "Segments", href: "/contacts/segments" },
        { label: "Attributes", href: "/contacts/attributes" },
        { label: "Import", href: "/contacts/import" },
        { label: "Blocked", href: "/contacts/blocked" },
      ]}
    />
  )
}

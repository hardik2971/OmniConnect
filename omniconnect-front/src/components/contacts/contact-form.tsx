"use client"

import { useQuery } from "@tanstack/react-query"
import { tagsApi, contactSourcesApi } from "@/api/contacts.api"
import { ResourceFormDialog, type FieldDef } from "@/components/shared/resource-form"
import type { ContactBody } from "@/api/contacts.api"
import type { Contact } from "@/types/models"

export function ContactFormDialog({
  open,
  onClose,
  contact,
  onSubmit,
}: {
  open: boolean
  onClose: () => void
  contact?: Contact | null
  onSubmit: (body: ContactBody) => Promise<unknown>
}) {
  const tags = useQuery({ queryKey: ["tags", "names"], queryFn: tagsApi.names, enabled: open })
  const sources = useQuery({ queryKey: ["contact-sources", "all"], queryFn: () => contactSourcesApi.list({ per_page: 100 }), enabled: open })
  const fields: FieldDef[] = [
    { name: "name", label: "Name", required: true, full: true },
    { name: "country_code", label: "Country code", required: true, placeholder: "91", hint: "Digits only, no +" },
    { name: "contact_no", label: "WhatsApp number", type: "tel", required: true, placeholder: "9876543210" },
    { name: "email", label: "Email", type: "email" },
    {
      name: "source",
      label: "Source",
      type: "select",
      options: (sources.data?.items ?? []).map((s) => ({ value: s.name, label: s.name })),
    },
    { name: "tags", label: "Tags", type: "chips", suggestions: Array.isArray(tags.data) ? tags.data : [] },
    { name: "allow_campaign", label: "Can receive campaigns", type: "switch", defaultValue: true, hint: "Turn off if this person opted out of marketing." },
  ]
  return (
    <ResourceFormDialog
      open={open}
      onClose={onClose}
      title={contact ? "Edit contact" : "Add a contact"}
      fields={fields}
      initial={contact ? { ...contact, tags: contact.tags ?? [] } : null}
      submitLabel={contact ? "Save" : "Add contact"}
      onSubmit={(v) =>
        onSubmit({
          name: String(v.name),
          country_code: String(v.country_code ?? "").replace(/\D/g, ""),
          contact_no: String(v.contact_no ?? "").replace(/\D/g, ""),
          email: (v.email as string) || undefined,
          source: (v.source as string) || undefined,
          tags: (v.tags as string[]) ?? [],
          allow_campaign: Boolean(v.allow_campaign),
        })
      }
    />
  )
}

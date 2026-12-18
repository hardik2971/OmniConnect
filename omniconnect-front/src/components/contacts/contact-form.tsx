"use client"

import { useMemo } from "react"
import { useQuery } from "@tanstack/react-query"
import { tagsApi, contactSourcesApi } from "@/api/contacts.api"
import { ResourceFormDialog, type FieldDef } from "@/components/shared/resource-form"
import type { ContactBody } from "@/api/contacts.api"
import { LIFECYCLE } from "@/components/contacts/lifecycle"
import { useT } from "@/lib/i18n"
import type { Contact, LifecycleStage } from "@/types/models"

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
  const t = useT()
  const tags = useQuery({ queryKey: ["tags", "names"], queryFn: tagsApi.names, enabled: open })
  const sources = useQuery({ queryKey: ["contact-sources", "all"], queryFn: () => contactSourcesApi.list({ per_page: 100 }), enabled: open })
  const tagNames = tags.data
  const sourceRows = sources.data?.items
  const currentSource = contact?.source
  // Stable references: the dialog resets its form whenever `fields` or `initial` change identity.
  const fields = useMemo<FieldDef[]>(() => {
    const sourceOptions = (sourceRows ?? [])
      .map((s) => (typeof s === "string" ? s : s?.name))
      .filter((n): n is string => typeof n === "string" && n !== "")
    if (currentSource && !sourceOptions.includes(currentSource)) sourceOptions.push(currentSource)
    return [
      { name: "name", label: "Name", required: true, full: true },
      { name: "country_code", label: "Country code", required: true, placeholder: "91", hint: "Digits only, no +" },
      { name: "contact_no", label: "WhatsApp number", type: "tel", required: true, placeholder: "9876543210" },
      { name: "email", label: "Email", type: "email" },
      { name: "company", label: "Company", max: 255 },
      { name: "lifecycle_stage", label: "Stage", type: "select", placeholder: "Not set", options: Object.entries(LIFECYCLE).map(([value, s]) => ({ value, label: s.label })) },
      { name: "source", label: "Source", type: "select", options: sourceOptions.map((n) => ({ value: n, label: n })) },
      { name: "tags", label: "Tags", type: "chips", suggestions: Array.isArray(tagNames) ? tagNames : [] },
      { name: "allow_campaign", label: "Can receive campaigns", type: "switch", defaultValue: true, hint: "Turn off if this person opted out of marketing." },
      {
        name: "email_opted_out",
        label: t("Unsubscribed from marketing email"),
        type: "switch",
        defaultValue: false,
        hint: t("Set by the unsubscribe link in campaign mail. Campaigns skip email for them and use their next channel."),
      },
    ]
  }, [sourceRows, tagNames, currentSource, t])
  const initial = useMemo(
    () =>
      contact
        ? {
            name: contact.name,
            country_code: contact.country_code ?? "",
            contact_no: contact.contact_no ?? "",
            email: contact.email ?? "",
            company: contact.company ?? "",
            lifecycle_stage: contact.lifecycle_stage ?? "",
            source: contact.source ?? "",
            tags: Array.isArray(contact.tags) ? contact.tags : [],
            allow_campaign: contact.allow_campaign !== false,
            email_opted_out: contact.email_opted_out === true,
          }
        : null,
    [contact],
  )

  return (
    <ResourceFormDialog
      open={open}
      onClose={onClose}
      title={contact ? "Edit contact" : "Add a contact"}
      fields={fields}
      initial={initial}
      submitLabel={contact ? "Save" : "Add contact"}
      onSubmit={(v) => {
        const body: ContactBody = {
          name: String(v.name),
          country_code: String(v.country_code ?? "").replace(/\D/g, ""),
          contact_no: String(v.contact_no ?? "").replace(/\D/g, ""),
          email: (v.email as string) || null,
          company: (v.company as string) || null,
          lifecycle_stage: (v.lifecycle_stage as LifecycleStage) || null,
          source: (v.source as string) || null,
          tags: (v.tags as string[]) ?? [],
          allow_campaign: Boolean(v.allow_campaign),
          email_opted_out: Boolean(v.email_opted_out),
        }
        // Editing: only send the number when it changed (a masked number can't be saved back).
        if (initial && String(v.contact_no ?? "") === initial.contact_no && String(v.country_code ?? "") === initial.country_code) {
          const { country_code: _cc, contact_no: _no, ...rest } = body
          void _cc
          void _no
          return onSubmit(rest as ContactBody)
        }
        return onSubmit(body)
      }}
    />
  )
}

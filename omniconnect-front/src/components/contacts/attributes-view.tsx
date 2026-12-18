"use client"

import { useState } from "react"
import { ListPlus } from "lucide-react"
import { attributeKeysApi } from "@/api/contacts.api"
import { Badge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Dialog } from "@/components/ui/dialog"
import { Field } from "@/components/ui/input"
import { ChipInput } from "@/components/shared/chip-input"
import { CrudSection } from "@/components/shared/crud-page"
import { PageHeader } from "@/components/shared/page-header"
import { ContactsNav } from "@/components/contacts/contacts-nav"
import { useMutate } from "@/hooks/use-mutate"
import { humanize } from "@/lib/utils"
import type { AttributeKey } from "@/types/models"
import { T, useT } from "@/lib/i18n"

const TYPES = ["text", "number", "date", "dropdown", "boolean"].map((t) => ({ value: t, label: humanize(t) }))

export function AttributesView() {
  const [bulk, setBulk] = useState(false)
  const [names, setNames] = useState<string[]>([])
  const t = useT()
  const addMany = useMutate(() => attributeKeysApi.bulk({ names }), {
    success: "Attributes added",
    invalidate: [["attribute-keys"]],
    onSuccess: () => {
      setBulk(false)
      setNames([])
    },
  })
  return (
    <>
      <PageHeader
        title="Contact attributes"
        description="Custom fields such as city, plan or birthday. Use them in segments and as template variables."
        actions={
          <Button variant="outline" onClick={() => setBulk(true)}>
            <ListPlus /> Add several
          </Button>
        }
      >
        <ContactsNav />
      </PageHeader>
      <CrudSection<AttributeKey>
        queryKey={["attribute-keys"]}
        api={attributeKeysApi}
        entity="Attribute"
        fields={[
          { name: "name", label: "Name", required: true, placeholder: "city", max: 255 },
          { name: "type", label: "Type", type: "select", options: TYPES, defaultValue: "text" },
          {
            name: "options",
            label: "Dropdown options",
            type: "chips",
            hint: "The choices people can pick from. Press Enter after each.",
            showWhen: (v) => v.type === "dropdown",
          },
        ]}
        toBody={(v) => ({ ...v, options: v.type === "dropdown" ? v.options : [] })}
        columns={[
          { key: "name", header: "Name", cell: (r) => <span className="font-medium">{r.name}</span> },
          { key: "type", header: "Type", cell: (r) => <Badge tone="info"><T>{humanize(r.type ?? "text")}</T></Badge> },
          {
            key: "options",
            header: "Options",
            hideOnMobile: true,
            cell: (r) => <span className="text-muted">{r.options?.length ? r.options.join(", ") : "—"}</span>,
          },
        ]}
      />
      <Dialog
        open={bulk}
        onClose={() => setBulk(false)}
        title="Add several attributes"
        footer={
          <>
            <Button variant="ghost" onClick={() => setBulk(false)}>
              Cancel
            </Button>
            <Button disabled={!names.length} loading={addMany.isPending} onClick={() => addMany.mutate(undefined)}>
              {names.length ? t("Add {n} attributes", { n: names.length }) : t("Add attributes")}
            </Button>
          </>
        }
      >
        <Field label="Attribute names" hint="Press Enter or comma after each name. They're created as text fields.">
          <ChipInput value={names} onChange={setNames} placeholder={t("city, plan, birthday")} />
        </Field>
      </Dialog>
    </>
  )
}

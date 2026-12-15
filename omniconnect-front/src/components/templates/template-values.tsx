"use client"

import { Field, Input, Select } from "@/components/ui/input"
import { MediaField } from "@/components/shared/media-field"
import { templateVariables } from "@/components/templates/whatsapp-preview"
import type { TemplateComponent } from "@/types/models"

interface BlockValues {
  /** Media link of the header. */
  media: string
  vars: Record<string, string>
  /** What replaces {{1}} in each website button that has it, in order. */
  links: string[]
}

/** What one send fills into a template: the message itself, and each card of a carousel. */
export interface TemplateValues extends BlockValues {
  cards: BlockValues[]
}

const part = (components: TemplateComponent[], type: TemplateComponent["type"]) => components.find((c) => c.type === type)
const isMedia = (c?: TemplateComponent) => !!c?.format && ["IMAGE", "VIDEO", "DOCUMENT"].includes(c.format)
export const cardsOf = (components: TemplateComponent[]) => part(components, "CAROUSEL")?.cards ?? []

/** The template's own file: ours, or the link Meta gives for an approved one. */
export function ownMedia(header?: TemplateComponent): string {
  if (!isMedia(header)) return ""
  const handle = (header?.example as { header_handle?: unknown[] } | undefined)?.header_handle?.[0]
  return header?.media_url ?? (typeof handle === "string" && /^https?:/i.test(handle) ? handle : "")
}

const dynamicLinks = (components: TemplateComponent[]) =>
  (part(components, "BUTTONS")?.buttons ?? []).flatMap((b) => (b.type === "URL" && b.url.includes("{{") ? [{ text: b.text, url: b.url }] : []))

const blockFor = (components: TemplateComponent[]): BlockValues => ({ media: ownMedia(part(components, "HEADER")), vars: {}, links: dynamicLinks(components).map(() => "") })

export const emptyValues = (components: TemplateComponent[]): TemplateValues => ({ ...blockFor(components), cards: cardsOf(components).map((c) => blockFor(c.components)) })

const blockReady = (components: TemplateComponent[], v?: BlockValues) =>
  !!v && templateVariables(components).every((k) => v.vars[k]?.trim()) && v.links.every((l) => l.trim()) && (!isMedia(part(components, "HEADER")) || /^https?:\/\//i.test(v.media))

export const valuesReady = (components: TemplateComponent[], v: TemplateValues) => blockReady(components, v) && cardsOf(components).every((c, i) => blockReady(c.components, v.cards[i]))

const list = (c: TemplateComponent | undefined, vars: Record<string, string>) => (c ? templateVariables([c]).map((k) => vars[k] ?? "") : [])

function blockVariables(components: TemplateComponent[], v: BlockValues): Record<string, unknown> {
  const header = part(components, "HEADER")
  const inHeader = header?.format === "TEXT" ? list(header, v.vars) : []
  return {
    body: list(part(components, "BODY"), v.vars),
    ...(inHeader.length ? { header: inHeader } : isMedia(header) && v.media ? { header: v.media } : {}),
    ...(v.links.length ? { buttons: v.links } : {}),
  }
}

/** The values as `TemplateComponentBuilder` reads them. */
export function toTemplateVariables(components: TemplateComponent[], v: TemplateValues): Record<string, unknown> {
  const cards = cardsOf(components)
  return { ...blockVariables(components, v), ...(cards.length ? { cards: cards.map((c, i) => blockVariables(c.components, v.cards[i])) } : {}) }
}

function BlockFields({
  components,
  value,
  onChange,
  fields,
  where = "",
}: {
  components: TemplateComponent[]
  value: BlockValues
  onChange: (v: BlockValues) => void
  fields?: { value: string; label: string }[]
  where?: string
}) {
  const keys = templateVariables(components)
  const links = dynamicLinks(components)
  const header = part(components, "HEADER")
  const media = header?.format === "VIDEO" ? "video" : header?.format === "DOCUMENT" ? "file" : "picture"
  return (
    <>
      {isMedia(header) && (
        <Field label={where ? `Card ${media}` : `Header ${media}`} hint={where ? undefined : "Everyone sees this above the message."} required>
          <MediaField label={where ? `${where} ${media}` : `Header ${media}`} format={header?.format} folder="campaigns" value={value.media} onChange={(media) => onChange({ ...value, media })} />
        </Field>
      )}
      {keys.map((k) => (
        <div key={k} className={fields ? "grid grid-cols-1 items-center gap-2 sm:grid-cols-[90px_1fr_180px]" : "grid grid-cols-1 items-center gap-2 sm:grid-cols-[90px_1fr]"}>
          <span className="font-mono text-xs text-muted">{`{{${k}}}`}</span>
          <Input
            value={value.vars[k] ?? ""}
            onChange={(e) => onChange({ ...value, vars: { ...value.vars, [k]: e.target.value } })}
            placeholder={fields ? "Text or a contact field" : "Text"}
            aria-label={`${where ? `${where}: value` : "Value"} for ${k}`}
          />
          {fields && (
            <Select aria-label={`${where ? `${where}: contact field` : "Contact field"} for ${k}`} value="" onChange={(e) => e.target.value && onChange({ ...value, vars: { ...value.vars, [k]: e.target.value } })}>
              <option value="">Insert contact field</option>
              {fields.map((f) => (
                <option key={f.value} value={f.value}>
                  {f.label}
                </option>
              ))}
            </Select>
          )}
        </div>
      ))}
      {links.map((l, i) => (
        <Field key={i} label={`End of the "${l.text}" link`} hint={`Added to ${l.url.replace(/\{\{.*$/, "")}`} required>
          <Input
            aria-label={`${where ? `${where}: end` : "End"} of the ${l.text} link`}
            value={value.links[i] ?? ""}
            onChange={(e) => onChange({ ...value, links: value.links.map((x, j) => (j === i ? e.target.value : x)) })}
          />
        </Field>
      ))}
    </>
  )
}

const needsInput = (components: TemplateComponent[]) => templateVariables(components).length > 0 || dynamicLinks(components).length > 0 || isMedia(part(components, "HEADER"))

/** Inputs for everything a template leaves open. `fields` adds a contact-field picker (campaigns). */
export function TemplateValueFields({
  components,
  value,
  onChange,
  fields,
}: {
  components: TemplateComponent[]
  value: TemplateValues
  onChange: (v: TemplateValues) => void
  fields?: { value: string; label: string }[]
}) {
  const cards = cardsOf(components)
  const top = needsInput(components)
  if (!top && !cards.some((c) => needsInput(c.components))) return null
  return (
    <div className="space-y-4 rounded-xl bg-surface-2/50 p-4">
      {top && (
        <div className="space-y-3">
          <p className="text-sm font-medium">Fill in the message</p>
          <BlockFields components={components} value={value} fields={fields} onChange={(b) => onChange({ ...value, ...b })} />
        </div>
      )}
      {cards.map((c, i) =>
        needsInput(c.components) && value.cards[i] ? (
          <div key={i} className="space-y-3">
            <p className="text-sm font-medium">Card {i + 1}</p>
            <BlockFields
              where={`Card ${i + 1}`}
              components={c.components}
              value={value.cards[i]}
              fields={fields}
              onChange={(b) => onChange({ ...value, cards: value.cards.map((x, j) => (j === i ? b : x)) })}
            />
          </div>
        ) : null,
      )}
    </div>
  )
}

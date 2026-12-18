"use client"

import { ArrowLeft, ArrowRight, Copy, Plus, Trash2 } from "lucide-react"
import { Button } from "@/components/ui/button"
import { Card, CardBody, CardHeader } from "@/components/ui/card"
import { Field, Input, Select, Textarea } from "@/components/ui/input"
import { Tabs } from "@/components/ui/tabs"
import { MediaField } from "@/components/shared/media-field"
import { ownMedia } from "@/components/templates/template-values"
import { templateVariables } from "@/components/templates/whatsapp-preview"
import { translate, useT } from "@/lib/i18n"
import type { TemplateButton, TemplateComponent } from "@/types/models"

type CardButtonType = "QUICK_REPLY" | "URL" | "PHONE_NUMBER"

interface CardButton {
  text: string
  /** Address, or phone number. */
  target: string
  /** Full sample address when the address has a variable. */
  example: string
}

export interface CarouselCard {
  key: string
  media: string
  text: string
  samples: Record<string, string>
  /** Always two, so a button kept off by the layout isn't lost. */
  buttons: [CardButton, CardButton]
}

export interface CarouselState {
  format: "IMAGE" | "VIDEO"
  /** The same on every card: WhatsApp requires it. */
  layout: CardButtonType[]
  cards: CarouselCard[]
}

export const CARD_TEXT = 160
const MAX_CARDS = 10

let n = 0
const button = (): CardButton => ({ text: "", target: "", example: "" })
const newCard = (from: Partial<CarouselCard> = {}): CarouselCard => ({ media: "", text: "", samples: {}, buttons: [button(), button()], ...from, key: `card${++n}` })

export const blankCarousel = (): CarouselState => ({ format: "IMAGE", layout: ["URL"], cards: [newCard(), newCard()] })

const bodyVars = (text: string) => templateVariables([{ type: "BODY", text }])
const hasVar = (s: string) => /\{\{\s*\w+\s*\}\}/.test(s)

export function carouselFrom(component: TemplateComponent): CarouselState {
  const cards = component.cards ?? []
  const find = (c: { components: TemplateComponent[] }, type: TemplateComponent["type"]) => c.components.find((x) => x.type === type)
  const first = cards[0]
  return {
    format: first && find(first, "HEADER")?.format === "VIDEO" ? "VIDEO" : "IMAGE",
    layout: ((first && find(first, "BUTTONS")?.buttons) ?? []).map((b) => b.type as CardButtonType),
    cards: cards.map((c) => {
      const body = find(c, "BODY")
      const ex = (body?.example as { body_text?: unknown[][] } | undefined)?.body_text?.[0] ?? []
      const buttons = (find(c, "BUTTONS")?.buttons ?? []).map((b) => ({
        text: b.text ?? "",
        target: b.type === "URL" ? b.url : b.type === "PHONE_NUMBER" ? b.phone_number : "",
        example: b.type === "URL" ? String([b.example].flat()[0] ?? "") : "",
      }))
      return newCard({
        media: ownMedia(find(c, "HEADER")),
        text: body?.text ?? "",
        samples: Object.fromEntries(bodyVars(body?.text ?? "").map((k, i) => [k, String(ex[i] ?? "")])),
        buttons: [buttons[0] ?? button(), buttons[1] ?? button()],
      })
    }),
  }
}

export function carouselComponent(s: CarouselState): TemplateComponent {
  return {
    type: "CAROUSEL",
    cards: s.cards.map((c) => {
      const vars = bodyVars(c.text)
      const buttons = s.layout.map((type, i): TemplateButton => {
        const b = c.buttons[i]
        if (type === "URL") return { type, text: b.text.trim(), url: b.target.trim(), ...(hasVar(b.target) ? { example: [b.example.trim()] } : {}) }
        return type === "PHONE_NUMBER" ? { type, text: b.text.trim(), phone_number: b.target.trim() } : { type, text: b.text.trim() }
      })
      return {
        components: [
          { type: "HEADER", format: s.format, ...(c.media ? { media_url: c.media } : {}) },
          ...(c.text.trim() ? [{ type: "BODY" as const, text: c.text.trim(), ...(vars.length ? { example: { body_text: [vars.map((v) => c.samples[v] || v)] } } : {}) }] : []),
          { type: "BUTTONS", buttons },
        ],
      }
    }),
  }
}

/** The first thing that stops a review, by card. Drafts need only what the API can store (`draft`). */
export function carouselProblem(s: CarouselState, draft: boolean): string | null {
  const withText = s.cards.filter((c) => c.text.trim()).length
  for (const [i, c] of s.cards.entries()) {
    const n = i + 1
    if (c.text.trim().length > CARD_TEXT) return translate("Card {n}: keep the text under {count} characters.", { n, count: CARD_TEXT })
    for (const [j, type] of s.layout.entries()) {
      const b = c.buttons[j]
      if (!b.text.trim()) return translate("Card {n}: write the text of button {button}.", { n, button: j + 1 })
      if (draft) continue
      if (type === "URL" && !/^https?:\/\/\S+\.\S+/.test(b.target)) return translate("Card {n}: give button {button} a full web address.", { n, button: j + 1 })
      if (type === "URL" && hasVar(b.target) && !/^https?:\/\/\S+$/.test(b.example)) return translate("Card {n}: give a sample of the full address of button {button}.", { n, button: j + 1 })
      if (type === "PHONE_NUMBER" && !/^\+?\d{7,15}$/.test(b.target.replace(/[\s()-]/g, ""))) return translate("Card {n}: give button {button} a phone number with country code.", { n, button: j + 1 })
    }
    if (draft) continue
    if (!c.media) return s.format === "VIDEO" ? translate("Card {n}: add the video.", { n }) : translate("Card {n}: add the picture.", { n })
    if (bodyVars(c.text).some((v) => !c.samples[v]?.trim())) return translate("Card {n}: give a sample for every variable.", { n })
  }
  return withText && withText < s.cards.length ? translate("Write a text on every card, or on none.") : null
}

const BUTTON_LABEL: Record<CardButtonType, string> = { QUICK_REPLY: "Quick reply", URL: "Website", PHONE_NUMBER: "Call" }

export function CarouselEditor({ value: s, onChange, error }: { value: CarouselState; onChange: (s: CarouselState) => void; error?: string }) {
  const t = useT()
  const setCard = (key: string, p: Partial<CarouselCard>) => onChange({ ...s, cards: s.cards.map((c) => (c.key === key ? { ...c, ...p } : c)) })
  const setButton = (c: CarouselCard, i: number, p: Partial<CardButton>) => setCard(c.key, { buttons: c.buttons.map((b, j) => (j === i ? { ...b, ...p } : b)) as CarouselCard["buttons"] })
  const move = (i: number, by: number) => {
    const cards = [...s.cards]
    const [c] = cards.splice(i, 1)
    cards.splice(i + by, 0, c)
    onChange({ ...s, cards })
  }
  const media = s.format === "VIDEO" ? "Video" : "Picture"

  return (
    <Card>
      <CardHeader title="Cards" description="2 to 10 cards people swipe through. WhatsApp wants every card built the same way." />
      <CardBody className="space-y-4">
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
          <Field label="On top of each card">
            <Tabs<CarouselState["format"]>
              size="sm"
              value={s.format}
              onChange={(format) => onChange({ ...s, format, cards: s.cards.map((c) => ({ ...c, media: "" })) })}
              items={[
                { value: "IMAGE", label: "Picture" },
                { value: "VIDEO", label: "Video" },
              ]}
            />
          </Field>
          {[0, 1].map((i) => (
            <Field key={i} label={i ? "Second button" : "First button"} htmlFor={`card-button-${i}`}>
              <Select
                id={`card-button-${i}`}
                value={s.layout[i] ?? ""}
                onChange={(e) => onChange({ ...s, layout: e.target.value ? (i ? [s.layout[0], e.target.value as CardButtonType] : [e.target.value as CardButtonType, ...s.layout.slice(1)]) : s.layout.slice(0, 1) })}
              >
                {i === 1 && <option value="">None</option>}
                {(Object.keys(BUTTON_LABEL) as CardButtonType[]).map((k) => (
                  <option key={k} value={k}>
                    {BUTTON_LABEL[k]}
                  </option>
                ))}
              </Select>
            </Field>
          ))}
        </div>

        {s.cards.map((c, i) => {
          const name = t("Card {n}", { n: i + 1 })
          return (
            <div key={c.key} role="group" aria-label={name} className="space-y-3 rounded-xl border border-border p-3 sm:p-4">
              <div className="flex items-center gap-1">
                <p className="flex-1 text-sm font-medium">{name}</p>
                <Button variant="ghost" size="icon-sm" aria-label={t("Move {name} earlier", { name })} disabled={i === 0} onClick={() => move(i, -1)}>
                  <ArrowLeft />
                </Button>
                <Button variant="ghost" size="icon-sm" aria-label={t("Move {name} later", { name })} disabled={i === s.cards.length - 1} onClick={() => move(i, 1)}>
                  <ArrowRight />
                </Button>
                <Button
                  variant="ghost"
                  size="icon-sm"
                  aria-label={t("Copy {name}", { name })}
                  disabled={s.cards.length >= MAX_CARDS}
                  onClick={() => onChange({ ...s, cards: [...s.cards.slice(0, i + 1), newCard(c), ...s.cards.slice(i + 1)] })}
                >
                  <Copy />
                </Button>
                <Button variant="ghost" size="icon-sm" aria-label={t("Delete {name}", { name })} disabled={s.cards.length <= 2} onClick={() => onChange({ ...s, cards: s.cards.filter((x) => x !== c) })}>
                  <Trash2 />
                </Button>
              </div>
              <MediaField label={media === "Video" ? t("{name} video", { name }) : t("{name} picture", { name })} format={s.format} value={c.media} onChange={(m) => setCard(c.key, { media: m })} />
              <Field hint={`${c.text.length}/${CARD_TEXT}`}>
                <Textarea className="min-h-[64px]" aria-label={t("{name} text", { name })} maxLength={CARD_TEXT} placeholder="Red running shoes, now {{1}}" value={c.text} onChange={(e) => setCard(c.key, { text: e.target.value })} />
              </Field>
              {bodyVars(c.text).map((v) => (
                <Input key={v} className="h-9" aria-label={t("{name} sample for {var}", { name, var: v })} placeholder={t("Sample for {var}", { var: `{{${v}}}` })} value={c.samples[v] ?? ""} onChange={(e) => setCard(c.key, { samples: { ...c.samples, [v]: e.target.value } })} />
              ))}
              {s.layout.map((type, j) => {
                const b = c.buttons[j]
                const label = t("{name} button {button}", { name, button: j + 1 })
                return (
                  <div key={j} className="flex flex-wrap items-center gap-2">
                    <span className="w-24 text-xs font-medium text-muted">{t(BUTTON_LABEL[type])}</span>
                    <Input className="h-9 min-w-32 flex-1" aria-label={t("{name} text", { name: label })} placeholder="Button text" maxLength={25} value={b.text} onChange={(e) => setButton(c, j, { text: e.target.value })} />
                    {type !== "QUICK_REPLY" && (
                      <Input
                        className="h-9 min-w-40 flex-1"
                        aria-label={type === "URL" ? t("{name} address", { name: label }) : t("{name} phone number", { name: label })}
                        placeholder={type === "URL" ? "https://" : "+14155550100"}
                        value={b.target}
                        onChange={(e) => setButton(c, j, { target: e.target.value })}
                      />
                    )}
                    {type === "URL" && hasVar(b.target) && (
                      <Input className="h-9 w-full" aria-label={t("{name} sample address", { name: label })} placeholder="Sample of the full address, for Meta's review" value={b.example} onChange={(e) => setButton(c, j, { example: e.target.value })} />
                    )}
                  </div>
                )
              })}
            </div>
          )
        })}
        {error && <p className="text-xs text-danger">{t(error)}</p>}
        <Button variant="outline" size="sm" disabled={s.cards.length >= MAX_CARDS} onClick={() => onChange({ ...s, cards: [...s.cards, newCard()] })}>
          <Plus /> Add card
        </Button>
      </CardBody>
    </Card>
  )
}

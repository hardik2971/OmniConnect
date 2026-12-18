"use client"

import { useRef } from "react"
import { Shuffle } from "lucide-react"
import { Button } from "@/components/ui/button"
import { Field, Select, Textarea } from "@/components/ui/input"
import { contactTextProblem, fillSample, vary, wordings } from "@/lib/contact-text"
import { useT } from "@/lib/i18n"
import { formatNumber } from "@/lib/utils"

export const MESSAGE_LIMIT = 4096

/** The message of a campaign that uses no template: contact fields and wordings that differ per person. */
export function MessageComposer({ value, onChange, fields }: { value: string; onChange: (v: string) => void; fields: { value: string; label: string }[] }) {
  const box = useRef<HTMLTextAreaElement>(null)
  const t = useT()
  const count = wordings(value)

  /** Puts text at the cursor and selects part of it, ready to be typed over. */
  const insert = (text: string, from = text.length, to = text.length) => {
    const el = box.current
    const at = el?.selectionStart ?? value.length
    onChange(value.slice(0, at) + text + value.slice(el?.selectionEnd ?? at))
    requestAnimationFrame(() => {
      el?.focus()
      el?.setSelectionRange(at + from, at + to)
    })
  }

  return (
    <div className="space-y-3">
      <div className="flex flex-wrap gap-2">
        <div className="w-52">
          <Select className="h-9" aria-label={t("Insert a contact field")} value="" onChange={(e) => e.target.value && insert(e.target.value)}>
            <option value="">Insert contact field</option>
            {fields.map((f) => (
              <option key={f.value} value={f.value}>
                {f.label}
              </option>
            ))}
          </Select>
        </div>
        <Button variant="outline" size="sm" className="h-9" onClick={() => insert("{Hi|Hello|Hey}", 1, 13)}>
          <Shuffle /> Add wordings
        </Button>
      </div>
      <Field
        error={contactTextProblem(value) ?? undefined}
        hint={
          <span className="flex flex-wrap justify-between gap-2">
            <span>{count > 1 ? t("{count} different versions. Each person gets one.", { count: formatNumber(count) }) : t("Write {Hi|Hello} to give people different wordings.")}</span>
            <span className="tabular-nums">
              {value.length}/{MESSAGE_LIMIT}
            </span>
          </span>
        }
      >
        <Textarea
          ref={box}
          aria-label="Message"
          maxLength={MESSAGE_LIMIT}
          className="min-h-[170px]"
          value={value}
          onChange={(e) => onChange(e.target.value)}
          placeholder={"{Hi|Hello} {{contact.first_name}}, thanks for your message today. Reply YES and we'll keep your size for you."}
        />
      </Field>
    </div>
  )
}

export const exampleText = (text: string, n: number) => fillSample(vary(text, n))

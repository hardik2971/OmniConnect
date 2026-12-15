"use client"

import { ArrowDown, ArrowUp, Copy, Plus, Trash2, X } from "lucide-react"
import { Button } from "@/components/ui/button"
import { Input, Select } from "@/components/ui/input"
import { Checkbox } from "@/components/ui/switch"
import { FIELD_TYPES, fieldProblem, hasHelp, isChoice, isText, type FormField } from "@/components/form-builder/form-types"
import type { FormFieldType } from "@/types/models"

export function QuestionCard({
  field: f,
  index,
  count,
  locked,
  showProblem,
  onChange,
  onMove,
  onCopy,
  onRemove,
}: {
  field: FormField
  index: number
  count: number
  locked: boolean
  showProblem: boolean
  onChange: (patch: Partial<FormField>) => void
  onMove: (by: -1 | 1) => void
  onCopy: () => void
  onRemove: () => void
}) {
  const n = index + 1
  const problem = showProblem ? fieldProblem(f) : null
  const setOption = (i: number, v: string) => onChange({ options: f.options.map((o, j) => (j === i ? v : o)) })
  return (
    <div role="group" aria-label={`Question ${n}`} className={`rounded-xl border bg-surface p-3 sm:p-4 ${problem ? "border-danger" : "border-border"}`}>
      <div className="flex flex-wrap items-center gap-2">
        <span className="grid size-6 place-items-center rounded-full bg-primary-soft text-xs font-semibold text-primary-strong">{n}</span>
        <div className="w-40">
          <Select
            className="h-8 text-[13px]"
            aria-label={`Type of question ${n}`}
            value={f.type}
            disabled={locked}
            onChange={(e) => {
              const type = e.target.value as FormFieldType
              onChange({ type, options: isChoice(type) ? (f.options.length ? f.options : ["", ""]) : f.options })
            }}
          >
            {FIELD_TYPES.map((t) => (
              <option key={t.type} value={t.type}>
                {t.label}
              </option>
            ))}
          </Select>
        </div>
        {!isText(f.type) && (
          <label className="flex min-h-8 cursor-pointer items-center gap-1.5 text-[13px]">
            <Checkbox checked={f.required} onCheckedChange={(required) => !locked && onChange({ required })} /> Required
          </label>
        )}
        {!locked && (
          <div className="ml-auto flex">
            <Button variant="ghost" size="icon-sm" aria-label={`Move question ${n} up`} disabled={index === 0} onClick={() => onMove(-1)}>
              <ArrowUp />
            </Button>
            <Button variant="ghost" size="icon-sm" aria-label={`Move question ${n} down`} disabled={index === count - 1} onClick={() => onMove(1)}>
              <ArrowDown />
            </Button>
            <Button variant="ghost" size="icon-sm" aria-label={`Copy question ${n}`} onClick={onCopy}>
              <Copy />
            </Button>
            <Button variant="ghost" size="icon-sm" aria-label={`Delete question ${n}`} onClick={onRemove}>
              <Trash2 />
            </Button>
          </div>
        )}
      </div>
      <div className="mt-3 space-y-2">
        <Input
          aria-label={`Text of question ${n}`}
          placeholder={isText(f.type) ? "Text to show" : f.type === "opt-in" ? "I agree to the terms" : "Your question"}
          maxLength={255}
          value={f.label}
          disabled={locked}
          onChange={(e) => onChange({ label: e.target.value })}
        />
        {isChoice(f.type) && (
          <div className="space-y-1.5">
            {f.options.map((o, i) => (
              <div key={i} className="flex items-center gap-2">
                <span className="w-5 text-right text-xs tabular-nums text-muted">{i + 1}.</span>
                <Input className="h-9 flex-1" aria-label={`Option ${i + 1} of question ${n}`} placeholder="Option" maxLength={255} value={o} disabled={locked} onChange={(e) => setOption(i, e.target.value)} />
                {!locked && (
                  <Button variant="ghost" size="icon-sm" aria-label={`Remove option ${i + 1} of question ${n}`} disabled={f.options.length < 2} onClick={() => onChange({ options: f.options.filter((_, j) => j !== i) })}>
                    <X />
                  </Button>
                )}
              </div>
            ))}
            {!locked && f.options.length < 50 && (
              <Button variant="ghost" size="sm" onClick={() => onChange({ options: [...f.options, ""] })}>
                <Plus /> Add option
              </Button>
            )}
          </div>
        )}
        {hasHelp(f.type) && (
          <Input
            className="h-9"
            aria-label={`Help text of question ${n}`}
            placeholder="Help text (optional)"
            maxLength={255}
            value={f.supporting_text}
            disabled={locked}
            onChange={(e) => onChange({ supporting_text: e.target.value })}
          />
        )}
        {problem && <p className="text-xs text-danger">{problem}</p>}
      </div>
    </div>
  )
}

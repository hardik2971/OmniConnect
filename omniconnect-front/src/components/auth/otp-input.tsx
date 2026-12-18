"use client"

import { useRef } from "react"
import { cn } from "@/lib/utils"
import { useT } from "@/lib/i18n"

/** Segmented one-time-code input with paste support. */
export function OtpInput({ value, onChange, length = 6, autoFocus }: { value: string; onChange: (v: string) => void; length?: number; autoFocus?: boolean }) {
  const t = useT()
  const refs = useRef<(HTMLInputElement | null)[]>([])
  const chars = value.padEnd(length, " ").slice(0, length).split("")
  const setAt = (i: number, c: string) => {
    const arr = chars.slice()
    arr[i] = c || " "
    onChange(arr.join("").replace(/\s+$/, ""))
  }
  return (
    <div className="flex justify-between gap-2" role="group" aria-label={t("Verification code")}>
      {chars.map((c, i) => (
        <input
          key={i}
          ref={(el) => {
            refs.current[i] = el
          }}
          inputMode="numeric"
          autoComplete={i === 0 ? "one-time-code" : "off"}
          autoFocus={autoFocus && i === 0}
          aria-label={t("Digit {n}", { n: i + 1 })}
          maxLength={1}
          value={c.trim()}
          onChange={(e) => {
            const d = e.target.value.replace(/\D/g, "").slice(-1)
            setAt(i, d)
            if (d) refs.current[i + 1]?.focus()
          }}
          onKeyDown={(e) => {
            if (e.key === "Backspace" && !c.trim()) refs.current[i - 1]?.focus()
          }}
          onPaste={(e) => {
            const d = e.clipboardData.getData("text").replace(/\D/g, "").slice(0, length)
            if (d) {
              e.preventDefault()
              onChange(d)
              refs.current[Math.min(d.length, length - 1)]?.focus()
            }
          }}
          className={cn(
            "h-12 w-full min-w-0 rounded-xl border border-border bg-surface text-center font-display text-xl font-semibold outline-none transition-[border-color,box-shadow] focus:border-primary focus:shadow-[0_0_0_3px_color-mix(in_oklab,var(--primary)_18%,transparent)]",
            c.trim() && "border-primary/60",
          )}
        />
      ))}
    </div>
  )
}

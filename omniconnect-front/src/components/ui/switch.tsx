"use client"

import { motion } from "framer-motion"
import { cn } from "@/lib/utils"
import { useT } from "@/lib/i18n"

export function Switch({
  checked,
  onCheckedChange,
  disabled,
  label,
  className,
  id,
}: {
  checked: boolean
  onCheckedChange: (v: boolean) => void
  disabled?: boolean
  label?: string
  className?: string
  id?: string
}) {
  const t = useT()
  return (
    <button
      id={id}
      type="button"
      role="switch"
      aria-checked={checked}
      aria-label={label && t(label)}
      disabled={disabled}
      onClick={() => onCheckedChange(!checked)}
      className={cn(
        "relative inline-flex h-6 w-11 shrink-0 items-center rounded-full p-0.5 transition-colors disabled:opacity-50 before:absolute before:-inset-2 before:content-['']",
        checked ? "bg-primary" : "bg-border",
        className,
      )}
    >
      <motion.span
        layout
        transition={{ type: "spring", stiffness: 600, damping: 32 }}
        className={cn("block size-5 rounded-full bg-white shadow-sm", checked ? "ml-auto" : "ml-0")}
      />
    </button>
  )
}

export function Checkbox({
  checked,
  onCheckedChange,
  label,
  className,
  indeterminate,
}: {
  checked: boolean
  onCheckedChange: (v: boolean) => void
  label?: string
  className?: string
  indeterminate?: boolean
}) {
  const t = useT()
  return (
    <input
      type="checkbox"
      aria-label={label && t(label)}
      checked={checked}
      ref={(el) => {
        if (el) el.indeterminate = !!indeterminate
      }}
      onChange={(e) => onCheckedChange(e.target.checked)}
      className={cn("size-4 rounded border-border accent-[var(--primary)]", className)}
    />
  )
}

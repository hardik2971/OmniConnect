"use client"

import { forwardRef, type InputHTMLAttributes, type ReactNode, type SelectHTMLAttributes, type TextareaHTMLAttributes } from "react"
import { ChevronDown } from "lucide-react"
import { useOptionTexts, useT, useTn } from "@/lib/i18n"
import { cn } from "@/lib/utils"

const field =
  "w-full rounded-[10px] border border-border bg-surface px-3 text-sm text-fg placeholder:text-muted/70 transition-[border-color,box-shadow] outline-none focus:border-primary focus:shadow-[0_0_0_3px_color-mix(in_oklab,var(--primary)_18%,transparent)] disabled:opacity-60 aria-[invalid=true]:border-danger"

export interface InputProps extends InputHTMLAttributes<HTMLInputElement> {
  icon?: ReactNode
  trailing?: ReactNode
}

export const Input = forwardRef<HTMLInputElement, InputProps>(function Input({ className, icon, trailing, ...rest }, ref) {
  const t = useT()
  const props = { ...rest, placeholder: rest.placeholder && t(rest.placeholder), "aria-label": rest["aria-label"] && t(rest["aria-label"]) }
  if (!icon && !trailing) return <input ref={ref} className={cn(field, "h-10", className)} {...props} />
  return (
    <div className="relative">
      {icon && <span className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-muted [&_svg]:size-4">{icon}</span>}
      <input ref={ref} className={cn(field, "h-10", icon && "pl-9", trailing && "pr-10", className)} {...props} />
      {trailing && <span className="absolute right-2 top-1/2 -translate-y-1/2">{trailing}</span>}
    </div>
  )
})

export const Textarea = forwardRef<HTMLTextAreaElement, TextareaHTMLAttributes<HTMLTextAreaElement>>(function Textarea(
  { className, ...props },
  ref,
) {
  const t = useT()
  return <textarea ref={ref} className={cn(field, "min-h-[96px] py-2.5 leading-relaxed", className)} {...props} placeholder={props.placeholder && t(props.placeholder)} />
})

export const Select = forwardRef<HTMLSelectElement, SelectHTMLAttributes<HTMLSelectElement>>(function Select(
  { className, children, ...props },
  ref,
) {
  const options = useOptionTexts()
  const t = useT()
  return (
    <div className="relative">
      <select ref={ref} className={cn(field, "h-10 appearance-none pr-9", className)} {...props} aria-label={props["aria-label"] && t(props["aria-label"])}>
        {options(children)}
      </select>
      <ChevronDown className="pointer-events-none absolute right-3 top-1/2 size-4 -translate-y-1/2 text-muted" />
    </div>
  )
})

export function Label({ className, ...props }: React.LabelHTMLAttributes<HTMLLabelElement>) {
  return <label className={cn("text-[13px] font-medium text-fg", className)} {...props} />
}

export function Field({
  label,
  hint,
  error,
  children,
  htmlFor,
  className,
  required,
}: {
  label?: ReactNode
  hint?: ReactNode
  error?: string
  children: ReactNode
  htmlFor?: string
  className?: string
  required?: boolean
}) {
  const t = useT()
  const tn = useTn()
  return (
    <div className={cn("flex flex-col gap-1.5", className)}>
      {label && (
        <Label htmlFor={htmlFor}>
          {tn(label)}
          {required && <span className="ml-0.5 text-danger">*</span>}
        </Label>
      )}
      {children}
      {error ? <p className="text-xs text-danger">{t(error)}</p> : hint ? <p className="text-xs text-muted">{tn(hint)}</p> : null}
    </div>
  )
}

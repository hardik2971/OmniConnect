"use client"

import { forwardRef, type ButtonHTMLAttributes } from "react"
import { Loader2 } from "lucide-react"
import { useT, useTn } from "@/lib/i18n"
import { cn } from "@/lib/utils"

export type ButtonVariant = "primary" | "secondary" | "ghost" | "outline" | "danger" | "accent" | "link"
export type ButtonSize = "sm" | "md" | "lg" | "icon" | "icon-sm"

const variants: Record<ButtonVariant, string> = {
  primary:
    "bg-primary text-primary-fg shadow-[inset_0_1px_0_rgba(255,255,255,0.18),0_1px_2px_rgba(6,43,42,0.25)] hover:bg-primary-strong",
  accent: "bg-accent text-accent-fg hover:brightness-110 shadow-[inset_0_1px_0_rgba(255,255,255,0.2)]",
  secondary: "bg-surface-2 text-fg hover:bg-primary-soft hover:text-primary-strong",
  outline: "border border-border bg-surface text-fg hover:border-primary/50 hover:bg-primary-soft/40",
  ghost: "text-muted hover:bg-surface-2 hover:text-fg",
  danger: "bg-danger text-white hover:brightness-110",
  link: "text-primary underline-offset-4 hover:underline px-0 h-auto",
}

const sizes: Record<ButtonSize, string> = {
  // Touch screens get a 40px target; desktop keeps the compact size.
  sm: "h-8 px-3 text-[13px] gap-1.5 rounded-md pointer-coarse:h-10",
  md: "h-10 px-4 text-sm gap-2 rounded-[10px]",
  lg: "h-12 px-6 text-[15px] gap-2 rounded-xl",
  icon: "h-10 w-10 rounded-[10px]",
  "icon-sm": "h-8 w-8 rounded-md pointer-coarse:h-10 pointer-coarse:w-10",
}

export interface ButtonProps extends ButtonHTMLAttributes<HTMLButtonElement> {
  variant?: ButtonVariant
  size?: ButtonSize
  loading?: boolean
}

export const Button = forwardRef<HTMLButtonElement, ButtonProps>(function Button(
  { className, variant = "primary", size = "md", loading, disabled, children, type = "button", ...props },
  ref,
) {
  const t = useT()
  const tn = useTn()
  const label = props["aria-label"]
  return (
    <button
      ref={ref}
      type={type}
      disabled={disabled || loading}
      className={cn(
        "relative inline-flex shrink-0 select-none items-center justify-center whitespace-nowrap font-medium transition-[background-color,color,box-shadow,transform,filter] duration-150 active:scale-[0.97] disabled:pointer-events-none disabled:opacity-50 [&_svg]:size-4 [&_svg]:shrink-0",
        variants[variant],
        sizes[size],
        className,
      )}
      {...props}
      aria-label={label && t(label)}
    >
      {loading && <Loader2 className="animate-spin" aria-hidden />}
      {tn(children)}
    </button>
  )
})

export function buttonClass(variant: ButtonVariant = "primary", size: ButtonSize = "md", className?: string) {
  return cn(
    "inline-flex shrink-0 items-center justify-center whitespace-nowrap font-medium transition-colors active:scale-[0.97] [&_svg]:size-4",
    variants[variant],
    sizes[size],
    className,
  )
}

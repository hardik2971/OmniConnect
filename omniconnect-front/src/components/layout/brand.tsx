import { useId } from "react"
import { cn } from "@/lib/utils"

/** OmniConnect mark: an open ring (the "O") with a chat tail and a live dot. */
export function BrandMark({ size = 32, className }: { size?: number; className?: string }) {
  // Unique per instance: a shared id breaks when the first copy sits in a display:none subtree.
  const gradient = `oc-g-${useId().replace(/:/g, "")}`
  return (
    <svg width={size} height={size} viewBox="0 0 40 40" className={className} aria-hidden>
      <defs>
        <linearGradient id={gradient} x1="0" y1="0" x2="1" y2="1">
          <stop offset="0" stopColor="#2fe0b3" />
          <stop offset="1" stopColor="#0e9f7e" />
        </linearGradient>
      </defs>
      <rect width="40" height="40" rx="11" fill={`url(#${gradient})`} />
      <path d="M20 9.5a10.5 10.5 0 1 0 6.9 18.4l4.1 1.6-1.4-4.3A10.5 10.5 0 0 0 20 9.5Z" fill="none" stroke="#fff" strokeWidth="3.2" strokeLinejoin="round" />
      <circle cx="20" cy="20" r="3.3" fill="#7c5cff" stroke="#fff" strokeWidth="1.6" />
    </svg>
  )
}

export function BrandWordmark({ className, collapsed }: { className?: string; collapsed?: boolean }) {
  return (
    <span className={cn("flex items-center gap-2.5", className)}>
      <BrandMark />
      {!collapsed && <span className="font-display text-[17px] font-semibold tracking-tight">OmniConnect</span>}
    </span>
  )
}

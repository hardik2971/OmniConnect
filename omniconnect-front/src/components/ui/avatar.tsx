/* eslint-disable @next/next/no-img-element */
import { cn, hueFor, initials } from "@/lib/utils"

export function Avatar({
  name,
  src,
  size = 36,
  className,
}: {
  name?: string | null
  src?: string | null
  size?: number
  className?: string
}) {
  const hue = hueFor(name)
  return (
    <span
      className={cn("relative inline-flex shrink-0 items-center justify-center overflow-hidden rounded-full font-semibold", className)}
      style={{
        width: size,
        height: size,
        fontSize: Math.max(10, size * 0.36),
        background: `linear-gradient(135deg, hsl(${hue} 60% 88%), hsl(${(hue + 40) % 360} 55% 78%))`,
        color: `hsl(${hue} 45% 26%)`,
      }}
    >
      {src ? <img src={src} alt={name ?? ""} className="size-full object-cover" /> : initials(name)}
    </span>
  )
}

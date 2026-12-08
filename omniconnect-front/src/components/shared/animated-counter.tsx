"use client"

import { useEffect, useRef } from "react"
import { animate, useInView, useReducedMotion } from "framer-motion"
import { formatNumber } from "@/lib/utils"

/** Counts up from 0 to `value` once it scrolls into view. */
export function AnimatedCounter({
  value,
  format = formatNumber,
  duration = 1.1,
  className,
}: {
  value: number
  format?: (n: number) => string
  duration?: number
  className?: string
}) {
  const ref = useRef<HTMLSpanElement>(null)
  const inView = useInView(ref, { once: true })
  const reduce = useReducedMotion()

  useEffect(() => {
    const el = ref.current
    if (!el) return
    if (!inView || reduce) {
      el.textContent = format(value)
      return
    }
    const controls = animate(0, value, {
      duration,
      ease: [0.16, 1, 0.3, 1],
      onUpdate: (v) => {
        el.textContent = format(Number.isInteger(value) ? Math.round(v) : Math.round(v * 10) / 10)
      },
    })
    return () => controls.stop()
  }, [value, inView, reduce, duration, format])

  return (
    <span ref={ref} className={className}>
      {format(0)}
    </span>
  )
}

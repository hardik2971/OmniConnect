import type { Transition, Variants } from "framer-motion"

export const spring: Transition = { type: "spring", stiffness: 380, damping: 32 }
export const ease = [0.2, 0.7, 0.2, 1] as const

export const staggerContainer: Variants = {
  hidden: {},
  show: { transition: { staggerChildren: 0.045, delayChildren: 0.04 } },
}

export const riseItem: Variants = {
  hidden: { opacity: 0, y: 10 },
  show: { opacity: 1, y: 0, transition: { duration: 0.35, ease } },
}

export const pageVariants: Variants = {
  initial: { opacity: 0, y: 8 },
  enter: { opacity: 1, y: 0, transition: { duration: 0.32, ease } },
}

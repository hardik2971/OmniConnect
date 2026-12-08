"use client"

import { motion, type HTMLMotionProps } from "framer-motion"
import { riseItem, staggerContainer } from "@/lib/motion"

export function Stagger({ children, className, ...props }: HTMLMotionProps<"div">) {
  return (
    <motion.div variants={staggerContainer} initial="hidden" animate="show" className={className} {...props}>
      {children}
    </motion.div>
  )
}

export function StaggerItem({ children, className, ...props }: HTMLMotionProps<"div">) {
  return (
    <motion.div variants={riseItem} className={className} {...props}>
      {children}
    </motion.div>
  )
}

export function FadeIn({ children, className, delay = 0 }: { children: React.ReactNode; className?: string; delay?: number }) {
  return (
    <motion.div className={className} initial={{ opacity: 0, y: 8 }} animate={{ opacity: 1, y: 0 }} transition={{ duration: 0.35, delay }}>
      {children}
    </motion.div>
  )
}

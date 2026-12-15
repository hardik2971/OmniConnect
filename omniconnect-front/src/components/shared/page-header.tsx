"use client"

import Link from "next/link"
import { ArrowLeft } from "lucide-react"
import { motion } from "framer-motion"
import { useT, useTn } from "@/lib/i18n"
import { cn } from "@/lib/utils"

export function PageHeader({
  title,
  description,
  actions,
  back,
  className,
  children,
}: {
  title: React.ReactNode
  description?: React.ReactNode
  actions?: React.ReactNode
  back?: string
  className?: string
  children?: React.ReactNode
}) {
  const t = useT()
  const tn = useTn()
  return (
    <motion.header
      initial={{ opacity: 0, y: 6 }}
      animate={{ opacity: 1, y: 0 }}
      transition={{ duration: 0.3 }}
      className={cn("mb-6 flex flex-col gap-4", className)}
    >
      <div className="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div className="min-w-0">
          {back && (
            <Link href={back} className="-mt-2.5 -mb-0.5 inline-flex items-center gap-1 py-2.5 text-[13px] text-muted hover:text-fg">
              <ArrowLeft className="size-3.5" /> {t("Back")}
            </Link>
          )}
          <h1 className="text-[26px] font-semibold leading-tight text-fg sm:text-[30px]">{tn(title)}</h1>
          {description && <p className="mt-1 max-w-2xl text-sm text-muted">{tn(description)}</p>}
        </div>
        {actions && <div className="flex flex-wrap items-center gap-2">{actions}</div>}
      </div>
      {children}
    </motion.header>
  )
}

"use client"

import Link from "next/link"
import { useSearchParams } from "next/navigation"
import { AnimatePresence, motion } from "framer-motion"
import { buttonClass } from "@/components/ui/button"
import { PageHeader } from "@/components/shared/page-header"
import { DOC_MODULES, DOCS } from "@/components/help/docs-content"
import { cn } from "@/lib/utils"

export function DocsView() {
  const slug = useSearchParams().get("doc") ?? DOCS[0].slug
  const doc = DOCS.find((d) => d.slug === slug) ?? DOCS[0]
  return (
    <>
      <PageHeader title="Guides" description="Step-by-step help, organised by feature." back="/help" />
      <div className="grid grid-cols-1 gap-8 lg:grid-cols-[240px_minmax(0,1fr)]">
        <nav aria-label="Guides" className="lg:sticky lg:top-24 lg:self-start">
          {DOC_MODULES.map((m) => {
            const items = DOCS.filter((d) => d.module === m)
            if (!items.length) return null
            return (
              <div key={m} className="mb-4">
                <p className="mb-1 px-2.5 text-[11px] font-medium text-muted">{m}</p>
                <ul>
                  {items.map((d) => (
                    <li key={d.slug}>
                      <Link
                        href={`/help/docs?doc=${d.slug}`}
                        className={cn(
                          "block rounded-lg px-2.5 py-1.5 text-[13.5px] transition-colors",
                          d.slug === doc.slug ? "bg-primary-soft font-medium text-primary-strong" : "text-muted hover:text-fg",
                        )}
                      >
                        {d.title}
                      </Link>
                    </li>
                  ))}
                </ul>
              </div>
            )
          })}
        </nav>
        <AnimatePresence mode="wait">
          <motion.article
            key={doc.slug}
            initial={{ opacity: 0, y: 8 }}
            animate={{ opacity: 1, y: 0 }}
            exit={{ opacity: 0, y: -6 }}
            transition={{ duration: 0.25 }}
            className="max-w-[68ch] rounded-[var(--radius-lg)] border border-border bg-surface p-6 shadow-soft sm:p-8"
          >
            <p className="text-sm text-primary">{doc.module}</p>
            <h2 className="mt-1 text-[28px] font-semibold leading-tight">{doc.title}</h2>
            <p className="mt-2 text-[15px] text-muted">{doc.summary}</p>
            {doc.sections.map((s) => (
              <section key={s.heading} className="mt-7">
                <h3 className="text-lg font-semibold">{s.heading}</h3>
                <ul className="mt-3 space-y-2.5 text-[15px] leading-relaxed">
                  {s.body.map((b) => (
                    <li key={b} className="flex gap-3">
                      <span className="mt-2.5 size-1.5 shrink-0 rounded-full bg-primary" />
                      <span>{b}</span>
                    </li>
                  ))}
                </ul>
              </section>
            ))}
            {doc.link && (
              <Link href={doc.link.href} className={buttonClass("primary", "md", "mt-8")}>
                {doc.link.label}
              </Link>
            )}
          </motion.article>
        </AnimatePresence>
      </div>
    </>
  )
}

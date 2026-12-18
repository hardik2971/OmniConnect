"use client"

import { useMemo, useState } from "react"
import Link from "next/link"
import { motion } from "framer-motion"
import { BookOpen, ChevronRight, Keyboard, LifeBuoy, Mail, Search } from "lucide-react"
import { Card, CardBody } from "@/components/ui/card"
import { Input } from "@/components/ui/input"
import { PageHeader } from "@/components/shared/page-header"
import { SubNav } from "@/components/shared/sub-nav"
import { EmptyState } from "@/components/shared/states"
import { Stagger, StaggerItem } from "@/components/shared/motion"
import { DOCS } from "@/components/help/docs-content"
import { env } from "@/lib/env"
import { T, useT } from "@/lib/i18n"

const SUPPORT_EMAIL = process.env.NEXT_PUBLIC_SUPPORT_EMAIL ?? ""

export function HelpView() {
  const [q, setQ] = useState("")
  const t = useT()
  const results = useMemo(() => {
    const s = q.trim().toLowerCase()
    if (!s) return DOCS
    return DOCS.filter((d) => [d.title, d.summary, d.module, ...d.sections.flatMap((x) => x.body)].join(" ").toLowerCase().includes(s))
  }, [q])

  return (
    <>
      <PageHeader title="Help" description="Guides for every part of OmniConnect, and a way to reach us.">
        <SubNav
          items={[
            { label: "Guides", href: "/help" },
            { label: "Support tickets", href: "/help/tickets" },
          ]}
        />
      </PageHeader>
      <motion.div initial={{ opacity: 0, y: 8 }} animate={{ opacity: 1, y: 0 }} className="lagoon-pattern mb-8 rounded-[var(--radius-xl)] p-6 text-white sm:p-8">
        <h2 className="text-2xl font-semibold">{t("What do you need help with?")}</h2>
        <div className="mt-4 max-w-xl">
          <Input
            icon={<Search />}
            value={q}
            onChange={(e) => setQ(e.target.value)}
            placeholder="Try “templates”, “assign” or “import”"
            aria-label="Search help"
            className="h-12 border-white/20 bg-white/95 text-[15px] text-lagoon dark:bg-surface dark:text-fg"
          />
        </div>
      </motion.div>

      {results.length === 0 ? (
        <EmptyState icon={<Search />} title="No guides match" description="Try a shorter word, or contact support below." />
      ) : (
        <Stagger className="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-3">
          {results.map((d) => (
            <StaggerItem key={d.slug}>
              <Link
                href={`/help/docs?doc=${d.slug}`}
                className="group flex h-full flex-col rounded-[var(--radius-lg)] border border-border bg-surface p-4 shadow-soft transition-all hover:-translate-y-0.5 hover:border-primary/40 hover:shadow-lift"
              >
                <span className="text-xs text-primary">{t(d.module)}</span>
                <span className="mt-1 font-medium">{t(d.title)}</span>
                <span className="mt-1 flex-1 text-[13px] text-muted">{t(d.summary)}</span>
                <span className="mt-3 inline-flex items-center gap-1 text-[13px] font-medium text-primary">
                  {t("Read guide")} <ChevronRight className="size-3.5 transition-transform group-hover:translate-x-0.5" />
                </span>
              </Link>
            </StaggerItem>
          ))}
        </Stagger>
      )}

      <div className="mt-8 grid grid-cols-1 gap-4 md:grid-cols-3">
        <Card>
          <CardBody className="flex gap-3">
            <BookOpen className="size-5 shrink-0 text-primary" />
            <div>
              <p className="font-medium">{t("All guides")}</p>
              <p className="text-sm text-muted">{t("Browse every guide, grouped by feature.")}</p>
              <Link href="/help/docs" className="mt-2 inline-block text-sm font-medium text-primary hover:underline">
                {t("Open the guides")}
              </Link>
            </div>
          </CardBody>
        </Card>
        <Card>
          <CardBody className="flex gap-3">
            <Keyboard className="size-5 shrink-0 text-accent" />
            <div>
              <p className="font-medium">{t("Keyboard shortcuts")}</p>
              <p className="text-sm text-muted">
                <kbd className="rounded border border-border px-1 text-xs">Ctrl K</kbd> <T>opens search anywhere. Type</T> <kbd className="rounded border border-border px-1 text-xs">/</kbd> <T>in the composer for canned responses.</T>
              </p>
            </div>
          </CardBody>
        </Card>
        <Card>
          <CardBody className="flex gap-3">
            <LifeBuoy className="size-5 shrink-0 text-info" />
            <div>
              <p className="font-medium">{t("Contact support")}</p>
              <p className="text-sm text-muted">{t("Tell us what you were doing and what you expected to happen.")}</p>
              <Link href="/help/tickets" className="mt-2 block text-sm font-medium text-primary hover:underline">
                {t("Open a support ticket")}
              </Link>
              <a
                href={SUPPORT_EMAIL ? `mailto:${SUPPORT_EMAIL}` : `${env.websiteUrl}/contact-sales`}
                target={SUPPORT_EMAIL ? undefined : "_blank"}
                rel="noreferrer"
                className="mt-2 inline-flex items-center gap-1.5 text-sm font-medium text-primary hover:underline"
              >
                <Mail className="size-4" /> {SUPPORT_EMAIL || t("Get in touch")}
              </a>
            </div>
          </CardBody>
        </Card>
      </div>
    </>
  )
}

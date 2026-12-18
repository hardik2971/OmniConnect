"use client"

import Link from "next/link"
import { ChevronRight } from "lucide-react"
import { PageHeader } from "@/components/shared/page-header"
import { Stagger, StaggerItem } from "@/components/shared/motion"
import { useSettingsSections } from "@/components/settings/settings-nav"
import { useT } from "@/lib/i18n"

export function SettingsOverview() {
  const t = useT()
  const sections = useSettingsSections()
  const groups = Array.from(new Set(sections.map((s) => s.group)))
  return (
    <>
      <PageHeader title="Settings" description="Manage your account, your workspace and how the inbox works." />
      {groups.map((g) => (
        <section key={g} className="mb-8">
          <h2 className="mb-3 text-[15px] font-semibold">{t(g)}</h2>
          <Stagger className="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-3">
            {sections
              .filter((s) => s.group === g)
              .map((s) => {
                const Icon = s.icon
                return (
                  <StaggerItem key={s.href}>
                    <Link
                      href={s.href}
                      className="group flex h-full items-start gap-3 rounded-[var(--radius-lg)] border border-border bg-surface p-4 shadow-soft transition-all hover:-translate-y-0.5 hover:border-primary/40 hover:shadow-lift"
                    >
                      <span className="flex size-9 shrink-0 items-center justify-center rounded-lg bg-primary-soft text-primary-strong">
                        <Icon className="size-[18px]" />
                      </span>
                      <span className="min-w-0 flex-1">
                        <span className="block font-medium">{t(s.label)}</span>
                        <span className="mt-0.5 block text-[13px] text-muted">{t(s.description)}</span>
                      </span>
                      <ChevronRight className="mt-1 size-4 text-muted transition-transform group-hover:translate-x-0.5 group-hover:text-primary" />
                    </Link>
                  </StaggerItem>
                )
              })}
          </Stagger>
        </section>
      ))}
    </>
  )
}

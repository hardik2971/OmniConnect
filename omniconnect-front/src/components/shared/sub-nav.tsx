"use client"

import { usePathname } from "next/navigation"
import { Tabs } from "@/components/ui/tabs"

/** Route tabs for a module's sibling pages. */
export function SubNav({ items, className }: { items: { label: string; href: string }[]; className?: string }) {
  const pathname = usePathname()
  const active = [...items].sort((a, b) => b.href.length - a.href.length).find((i) => pathname === i.href || pathname.startsWith(i.href + "/"))
  return (
    <Tabs
      className={className}
      value={active?.href ?? items[0].href}
      items={items.map((i) => ({ value: i.href, label: i.label, href: i.href }))}
    />
  )
}

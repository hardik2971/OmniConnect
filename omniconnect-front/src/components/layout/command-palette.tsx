"use client"

import { useEffect, useMemo, useRef, useState } from "react"
import { useRouter } from "next/navigation"
import { createPortal } from "react-dom"
import { AnimatePresence, motion } from "framer-motion"
import { useTheme } from "next-themes"
import { CornerDownLeft, FilePlus2, Megaphone, Moon, Search, Sparkles, UserPlus, Workflow } from "lucide-react"
import { useVisibleNav } from "@/components/layout/sidebar"
import { useMounted } from "@/components/ui/dialog"
import { useAiEnabled } from "@/hooks/use-ai-enabled"
import { useT } from "@/lib/i18n"
import { useUiStore } from "@/store/ui-store"
import { cn } from "@/lib/utils"

interface Cmd {
  id: string
  label: string
  group: string
  icon?: React.ReactNode
  run: () => void
  keywords?: string
}

export function CommandPalette() {
  const open = useUiStore((s) => s.palette)
  const setOpen = useUiStore((s) => s.setPalette)
  const openAssistant = useUiStore((s) => s.openAssistant)
  const aiEnabled = useAiEnabled()
  const t = useT()
  const router = useRouter()
  const { resolvedTheme, setTheme } = useTheme()
  const groups = useVisibleNav()
  const mounted = useMounted()
  const [q, setQ] = useState("")
  const [idx, setIdx] = useState(0)
  const input = useRef<HTMLInputElement>(null)

  useEffect(() => {
    const onKey = (e: KeyboardEvent) => {
      if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === "k") {
        e.preventDefault()
        setOpen(!useUiStore.getState().palette)
      }
    }
    window.addEventListener("keydown", onKey)
    return () => window.removeEventListener("keydown", onKey)
  }, [setOpen])

  const commands = useMemo<Cmd[]>(() => {
    const go = (href: string) => () => router.push(href)
    const nav: Cmd[] = groups.flatMap((g) =>
      g.items.flatMap((i) => {
        const Icon = i.icon
        const base: Cmd = { id: i.href, label: t(i.label), group: "Go to", icon: <Icon />, run: go(i.href), keywords: i.label }
        const kids: Cmd[] = (i.children ?? [])
          .filter((c) => c.href !== i.href)
          .map((c) => ({ id: c.href, label: `${t(i.label)}: ${t(c.label)}`, group: "Go to", icon: <Icon />, run: go(c.href), keywords: `${i.label} ${c.label}` }))
        return [base, ...kids]
      }),
    )
    const actions: Cmd[] = [
      ...(aiEnabled ? [{ id: "assistant", label: "Ask the assistant", group: "Actions", icon: <Sparkles />, run: () => openAssistant(), keywords: "ai copilot help question" }] : []),
      { id: "new-campaign", label: "Create a campaign", group: "Actions", icon: <Megaphone />, run: go("/campaigns/new"), keywords: "broadcast" },
      { id: "new-template", label: "Create a message template", group: "Actions", icon: <FilePlus2 />, run: go("/campaigns/templates/new") },
      { id: "new-contact", label: "Add contacts", group: "Actions", icon: <UserPlus />, run: go("/contacts/import"), keywords: "import csv" },
      { id: "new-bot", label: "Build a chatbot", group: "Actions", icon: <Workflow />, run: go("/automations/chatbots") },
      {
        id: "theme",
        label: resolvedTheme === "dark" ? "Switch to light mode" : "Switch to dark mode",
        group: "Actions",
        icon: <Moon />,
        run: () => setTheme(resolvedTheme === "dark" ? "light" : "dark"),
        keywords: "theme dark light",
      },
    ]
    return [...actions.map((a) => ({ ...a, label: t(a.label), keywords: `${a.label} ${a.keywords ?? ""}` })), ...nav]
  }, [groups, router, resolvedTheme, setTheme, aiEnabled, openAssistant, t])

  const filtered = useMemo(() => {
    const s = q.trim().toLowerCase()
    if (!s) return commands
    const found = commands.filter((c) => `${c.label} ${c.keywords ?? ""}`.toLowerCase().includes(s))
    if (found.length || !aiEnabled) return found
    // Nothing by that name: it may be a question.
    return [{ id: "ask", label: t("Ask the assistant: “{question}”", { question: q.trim() }), group: "Actions", icon: <Sparkles />, run: () => openAssistant(q.trim()) }]
  }, [q, commands, aiEnabled, openAssistant, t])

  const close = () => {
    setOpen(false)
    setQ("")
    setIdx(0)
  }
  const run = (c?: Cmd) => {
    if (!c) return
    close()
    c.run()
  }

  if (!mounted) return null
  return createPortal(
    <AnimatePresence>
      {open && (
        <div className="fixed inset-0 z-[70] flex items-start justify-center px-4 pt-[12vh]">
          <motion.div className="absolute inset-0 bg-lagoon/40 backdrop-blur-sm" initial={{ opacity: 0 }} animate={{ opacity: 1 }} exit={{ opacity: 0 }} onClick={close} />
          <motion.div
            role="dialog"
            aria-modal="true"
            aria-label={t("Command palette")}
            initial={{ opacity: 0, y: -12, scale: 0.98 }}
            animate={{ opacity: 1, y: 0, scale: 1 }}
            exit={{ opacity: 0, y: -8, scale: 0.98 }}
            transition={{ type: "spring", stiffness: 500, damping: 36 }}
            onAnimationComplete={() => input.current?.focus()}
            className="relative w-full max-w-xl overflow-hidden rounded-2xl border border-border bg-surface shadow-float"
          >
            <div className="flex items-center gap-3 border-b border-border px-4">
              <Search className="size-4 text-muted" />
              <input
                ref={input}
                autoFocus
                value={q}
                onChange={(e) => {
                  setQ(e.target.value)
                  setIdx(0)
                }}
                onKeyDown={(e) => {
                  if (e.key === "Escape") close()
                  if (e.key === "ArrowDown") {
                    e.preventDefault()
                    setIdx((i) => Math.min(i + 1, filtered.length - 1))
                  }
                  if (e.key === "ArrowUp") {
                    e.preventDefault()
                    setIdx((i) => Math.max(i - 1, 0))
                  }
                  if (e.key === "Enter") run(filtered[idx])
                }}
                placeholder={t("Jump to a page or run an action")}
                className="h-14 flex-1 bg-transparent text-[15px] outline-none placeholder:text-muted"
              />
              <kbd className="rounded border border-border px-1.5 text-[11px] text-muted">Esc</kbd>
            </div>
            <ul className="scrollbar-thin max-h-[50vh] overflow-y-auto p-2" role="listbox">
              {filtered.length === 0 && <li className="px-3 py-8 text-center text-sm text-muted">{t("No pages or actions match “{q}”.", { q })}</li>}
              {filtered.map((c, i) => {
                const header = c.group !== filtered[i - 1]?.group ? c.group : null
                return (
                  <li key={c.id} role="option" aria-selected={i === idx}>
                    {header && <p className="px-3 pb-1 pt-2 text-[11px] font-medium text-muted">{t(header)}</p>}
                    <button
                      onMouseEnter={() => setIdx(i)}
                      onClick={() => run(c)}
                      className={cn(
                        "flex w-full items-center gap-3 rounded-lg px-3 py-2 text-left text-sm [&_svg]:size-4",
                        i === idx ? "bg-primary-soft text-primary-strong" : "text-fg",
                      )}
                    >
                      <span className={i === idx ? "text-primary" : "text-muted"}>{c.icon}</span>
                      <span className="flex-1">{c.label}</span>
                      {i === idx && <CornerDownLeft className="opacity-60" />}
                    </button>
                  </li>
                )
              })}
            </ul>
          </motion.div>
        </div>
      )}
    </AnimatePresence>,
    document.body,
  )
}

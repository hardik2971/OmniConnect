"use client"

import { motion } from "framer-motion"
import { Check, CheckCheck } from "lucide-react"
import { BrandWordmark } from "@/components/layout/brand"
import { LanguageMenu } from "@/components/layout/language-menu"
import { ThemeToggle } from "@/components/layout/topbar"
import { useT, useTn } from "@/lib/i18n"

const THREAD = [
  { from: "in", text: "Hi! Is the blue runner back in size 42?", delay: 0.4 },
  { from: "bot", text: "It is. Want me to hold a pair for you?", delay: 1.2 },
  { from: "in", text: "Yes please 🙌", delay: 2.0 },
  { from: "out", text: "Done. Here's your payment link, valid for 24h.", delay: 2.8 },
] as const

/** A live-looking WhatsApp thread: the product, shown rather than described. */
function ThreadDemo() {
  const t = useT()
  return (
    <div className="relative w-full max-w-sm space-y-2.5">
      {THREAD.map((m, i) => (
        <motion.div
          key={i}
          initial={{ opacity: 0, y: 14, scale: 0.96 }}
          animate={{ opacity: 1, y: 0, scale: 1 }}
          transition={{ delay: m.delay, type: "spring", stiffness: 260, damping: 22 }}
          className={m.from === "in" ? "flex justify-start" : "flex justify-end"}
        >
          <div
            className={
              m.from === "in"
                ? "max-w-[80%] rounded-2xl rounded-bl-md bg-white/10 px-3.5 py-2 text-sm text-white backdrop-blur"
                : m.from === "bot"
                  ? "max-w-[80%] rounded-2xl rounded-br-md bg-accent/85 px-3.5 py-2 text-sm text-white"
                  : "max-w-[80%] rounded-2xl rounded-br-md bg-primary px-3.5 py-2 text-sm text-white"
            }
          >
            {m.from === "bot" && <span className="mb-0.5 block text-[10px] font-medium text-white/70">{t("Chatbot")}</span>}
            {t(m.text)}
            {m.from !== "in" && (
              <span className="ml-2 inline-flex translate-y-0.5 text-white/70">
                {m.from === "out" ? <CheckCheck className="size-3.5" /> : <Check className="size-3.5" />}
              </span>
            )}
          </div>
        </motion.div>
      ))}
      <motion.div
        initial={{ opacity: 0 }}
        animate={{ opacity: [0, 1, 1, 0] }}
        transition={{ delay: 3.6, duration: 2.4, repeat: Infinity, repeatDelay: 1 }}
        className="flex w-14 items-center justify-center gap-1 rounded-full bg-white/10 py-2"
      >
        {[0, 1, 2].map((d) => (
          <motion.span key={d} className="size-1.5 rounded-full bg-white/80" animate={{ y: [0, -3, 0] }} transition={{ duration: 0.8, repeat: Infinity, delay: d * 0.15 }} />
        ))}
      </motion.div>
    </div>
  )
}

export function AuthLayout({ children }: { children: React.ReactNode }) {
  const t = useT()
  return (
    <div className="grid grid-cols-1 min-h-dvh lg:grid-cols-[minmax(0,1fr)_minmax(0,1.05fr)]">
      <aside className="lagoon-pattern relative hidden flex-col justify-between overflow-hidden p-10 text-white lg:flex">
        <BrandWordmark />
        <div className="flex flex-1 items-center">
          <div className="w-full">
            <h2 className="mb-2 max-w-md text-[34px] font-semibold leading-[1.1]">{t("Every WhatsApp conversation, one shared inbox.")}</h2>
            <p className="mb-10 max-w-md text-[15px] text-lagoon-fg/80">
              {t("Reply as a team, automate the routine with chatbots, and turn chats into orders.")}
            </p>
            <ThreadDemo />
          </div>
        </div>
        <p className="text-xs text-lagoon-muted">{t("Built on the WhatsApp Business Platform.")}</p>
      </aside>
      <main className="relative flex flex-col">
        <div className="flex items-center justify-between p-5 lg:justify-end">
          <span className="lg:hidden">
            <BrandWordmark />
          </span>
          <div className="flex items-center gap-1">
            <LanguageMenu />
            <ThemeToggle />
          </div>
        </div>
        <div className="flex flex-1 items-center justify-center px-5 pb-12">
          <motion.div initial={{ opacity: 0, y: 12 }} animate={{ opacity: 1, y: 0 }} transition={{ duration: 0.4 }} className="w-full max-w-[400px]">
            {children}
          </motion.div>
        </div>
      </main>
    </div>
  )
}

export function AuthHeading({ title, subtitle }: { title: string; subtitle?: React.ReactNode }) {
  const tn = useTn()
  return (
    <div className="mb-7">
      <h1 className="text-[28px] font-semibold leading-tight">{tn(title)}</h1>
      {subtitle && <p className="mt-1.5 text-sm text-muted">{tn(subtitle)}</p>}
    </div>
  )
}

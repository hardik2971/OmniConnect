"use client";

import { useEffect, useState } from "react";
import { AnimatePresence, motion, useReducedMotion } from "framer-motion";
import { Bot, CreditCard, Search, Tag, UserCheck } from "lucide-react";
import { DoubleTick } from "@/components/ui/icons";
import { cn } from "@/lib/utils";

type Step =
  | { kind: "in"; text: string }
  | { kind: "bot"; text: string; buttons?: string[] }
  | { kind: "product"; name: string; price: string }
  | { kind: "event"; text: string; tone: "pay" | "assign" }
  | { kind: "agent"; text: string; by: string };

const script: { step: Step; wait: number }[] = [
  { step: { kind: "in", text: "Hi! Saw your ad for the linen kurta. Do you have it in M?" }, wait: 900 },
  { step: { kind: "bot", text: "Yes, size M is in stock in Indigo and Sand. Which would you like?", buttons: ["Indigo", "Sand"] }, wait: 1700 },
  { step: { kind: "in", text: "Indigo please" }, wait: 1500 },
  { step: { kind: "product", name: "Handloom linen kurta, Indigo, M", price: "₹2,490" }, wait: 1500 },
  { step: { kind: "event", text: "Paid ₹2,490 via UPI", tone: "pay" }, wait: 1900 },
  { step: { kind: "event", text: "Assigned to Arjun in Sales", tone: "assign" }, wait: 1100 },
  { step: { kind: "agent", text: "Thank you, Priya! It ships today and you'll get tracking here.", by: "Arjun" }, wait: 1500 },
];

const chats = [
  { name: "Priya Sharma", preview: "Indigo please", time: "now", unread: 2, active: true, color: "bg-brand-400", channel: "WhatsApp" },
  { name: "Rahul K.", preview: "Is COD available?", time: "2m", unread: 1, color: "bg-volt-400", channel: "Instagram" },
  { name: "Meera J.", preview: "Price for the sand one?", time: "6m", color: "bg-[#f0a6ca]", channel: "Messenger" },
  { name: "Vikram S.", preview: "Re: Order 2291 delivered", time: "1h", color: "bg-tick", channel: "Email" },
];

export function HeroChat() {
  const reduce = useReducedMotion();
  const [count, setCount] = useState(1);
  const [typing, setTyping] = useState(false);

  useEffect(() => {
    if (reduce) return;
    let cancelled = false;
    const timers: ReturnType<typeof setTimeout>[] = [];
    const run = (i: number) => {
      if (cancelled) return;
      if (i >= script.length) {
        timers.push(setTimeout(() => {
          setCount(1);
          run(1);
        }, 4200));
        return;
      }
      const isBot = script[i].step.kind === "bot" || script[i].step.kind === "product";
      if (isBot) timers.push(setTimeout(() => setTyping(true), Math.max(script[i].wait - 900, 200)));
      timers.push(
        setTimeout(() => {
          setTyping(false);
          setCount(i + 1);
          run(i + 1);
        }, script[i].wait),
      );
    };
    run(1);
    return () => {
      cancelled = true;
      timers.forEach(clearTimeout);
    };
  }, [reduce]);

  const visible = reduce ? script.length : count;

  return (
    <div className="relative" aria-label="Example: a WhatsApp conversation handled in the OmniConnect inbox" role="img">
      <div className="glass overflow-hidden rounded-[2rem] p-2 shadow-[0_40px_120px_-30px_rgb(0_0_0/0.6)]">
        <div className="grid overflow-hidden rounded-[1.6rem] bg-white text-ink sm:grid-cols-[13.5rem_1fr]">
          {/* Inbox list */}
          <div className="hidden border-r border-line bg-paper/70 sm:block">
            <div className="flex items-center justify-between px-4 pt-4 pb-3">
              <span className="font-display text-[0.95rem] font-semibold">Inbox</span>
              <span className="rounded-full bg-brand-100 px-2 py-0.5 text-[11px] font-semibold text-brand-600">12 open</span>
            </div>
            <div className="mx-3 mb-2 flex items-center gap-2 rounded-xl border border-line bg-white px-2.5 py-1.5 text-xs text-muted">
              <Search className="size-3.5" aria-hidden /> Search chats
            </div>
            <ul className="space-y-0.5 px-2 pb-3">
              {chats.map((c) => (
                <li
                  key={c.name}
                  className={cn("flex items-center gap-2.5 rounded-xl px-2 py-2", c.active && "bg-white shadow-[0_2px_10px_-4px_rgb(5_43_38/0.25)]")}
                >
                  <span className={cn("flex size-8 shrink-0 items-center justify-center rounded-full text-xs font-semibold text-white", c.color)}>
                    {c.name[0]}
                  </span>
                  <span className="min-w-0 flex-1">
                    <span className="flex items-center justify-between text-[13px] font-semibold">
                      <span className="truncate">{c.name}</span>
                      <span className="ml-1 shrink-0 text-[10px] font-normal text-muted">{c.time}</span>
                    </span>
                    <span className="block truncate text-xs text-muted">
                      <span className="font-semibold text-ink/60">{c.channel}</span> {c.preview}
                    </span>
                  </span>
                  {c.unread && (
                    <span className="flex size-4.5 shrink-0 items-center justify-center rounded-full bg-brand-500 text-[10px] font-bold text-white">
                      {c.unread}
                    </span>
                  )}
                </li>
              ))}
            </ul>
          </div>

          {/* Thread */}
          <div className="flex h-[27rem] flex-col sm:h-[29rem]">
            <div className="flex items-center gap-3 border-b border-line px-4 py-3">
              <span className="flex size-9 items-center justify-center rounded-full bg-brand-400 text-sm font-semibold text-white">P</span>
              <div className="min-w-0 flex-1">
                <p className="text-sm font-semibold">Priya Sharma</p>
                <p className="flex items-center gap-1 text-[11px] text-muted">
                  <Tag className="size-3" aria-hidden /> ad-lead, Summer linen campaign
                </p>
              </div>
              <span className="hidden rounded-full bg-volt-100 px-2.5 py-1 text-[11px] font-semibold text-volt-600 sm:inline-flex sm:items-center sm:gap-1">
                <Bot className="size-3" aria-hidden /> AI agent on
              </span>
            </div>
            <div className="relative flex flex-1 flex-col justify-end gap-2 overflow-hidden bg-[#efeae2] px-3 py-4 sm:px-4">
              <AnimatePresence initial={false}>
                {script.slice(0, visible).map(({ step }, i) => (
                  <motion.div
                    key={`${i}-${step.kind}`}
                    layout
                    initial={{ opacity: 0, y: 14, scale: 0.97 }}
                    animate={{ opacity: 1, y: 0, scale: 1 }}
                    exit={{ opacity: 0 }}
                    transition={{ duration: 0.35, ease: [0.22, 1, 0.36, 1] }}
                    className="flex flex-col"
                  >
                    <Message step={step} />
                  </motion.div>
                ))}
                {typing && (
                  <motion.div
                    key="typing"
                    layout
                    initial={{ opacity: 0, y: 8 }}
                    animate={{ opacity: 1, y: 0 }}
                    exit={{ opacity: 0 }}
                    className="flex items-center gap-1 self-end rounded-2xl bg-volt-100 px-3 py-2.5"
                  >
                    {[0, 1, 2].map((d) => (
                      <motion.span
                        key={d}
                        className="size-1.5 rounded-full bg-volt-500"
                        animate={{ opacity: [0.3, 1, 0.3] }}
                        transition={{ duration: 0.9, repeat: Infinity, delay: d * 0.15 }}
                      />
                    ))}
                  </motion.div>
                )}
              </AnimatePresence>
            </div>
            <div className="flex items-center gap-2 border-t border-line px-3 py-2.5">
              <span className="flex-1 rounded-full bg-paper px-4 py-2 text-xs text-muted">Reply as Arjun, or type / for quick replies</span>
              <span className="flex size-8 items-center justify-center rounded-full bg-brand-500 text-white">
                <svg viewBox="0 0 24 24" className="size-4" fill="currentColor" aria-hidden>
                  <path d="M3 20.5V14l8-2-8-2V3.5L22 12 3 20.5Z" />
                </svg>
              </span>
            </div>
          </div>
        </div>
      </div>

      {/* Floating context chips */}
      <motion.div
        className="absolute -top-5 left-8 hidden items-center gap-2 rounded-2xl border border-white/10 bg-lagoon-950/95 px-3 py-2 text-xs font-medium text-white shadow-xl md:flex"
        initial={{ opacity: 0, x: -16 }}
        animate={{ opacity: 1, x: 0 }}
        transition={{ delay: 0.9, duration: 0.6 }}
      >
        <UserCheck className="size-4 text-brand-300" aria-hidden /> Auto-assigned in 4s
      </motion.div>
      <motion.div
        className="absolute right-8 -bottom-5 hidden items-center gap-2 rounded-2xl border border-white/10 bg-lagoon-950/95 px-3 py-2 text-xs font-medium text-white shadow-xl md:flex"
        initial={{ opacity: 0, x: 16 }}
        animate={{ opacity: 1, x: 0 }}
        transition={{ delay: 1.3, duration: 0.6 }}
      >
        <CreditCard className="size-4 text-brand-300" aria-hidden /> Paid in chat, 2 taps
      </motion.div>
    </div>
  );
}

function Message({ step }: { step: Step }) {
  switch (step.kind) {
    case "in":
      return (
        <div className="bubble max-w-[80%] self-start bg-white px-3.5 py-2 text-[13px] leading-snug shadow-sm">
          {step.text}
          <span className="ml-2 align-bottom text-[10px] text-muted">10:42</span>
        </div>
      );
    case "bot":
      return (
        <div className="max-w-[82%] self-end">
          <div className="bubble-r bg-volt-100 px-3.5 py-2 text-[13px] leading-snug">
            <span className="mb-0.5 flex items-center gap-1 text-[10px] font-semibold text-volt-600">
              <Bot className="size-3" aria-hidden /> OmniConnect AI
            </span>
            {step.text}
          </div>
          {step.buttons && (
            <div className="mt-1 grid grid-cols-2 gap-1">
              {step.buttons.map((b) => (
                <span key={b} className="rounded-xl bg-white py-1.5 text-center text-[12px] font-semibold text-tick shadow-sm">
                  {b}
                </span>
              ))}
            </div>
          )}
        </div>
      );
    case "product":
      return (
        <div className="w-56 self-end overflow-hidden rounded-2xl bg-white shadow-sm">
          <div className="relative h-20 bg-gradient-to-br from-[#2b3f86] via-[#3d56a8] to-[#1f2d63]">
            <span className="absolute inset-x-6 bottom-0 top-3 rounded-t-[2.5rem] bg-[#4a64c2]/70" />
          </div>
          <div className="p-2.5">
            <p className="text-[12px] font-semibold leading-tight">{step.name}</p>
            <p className="mt-0.5 text-[12px] text-muted">{step.price}</p>
            <span className="mt-2 flex items-center justify-center gap-1 rounded-lg bg-brand-500 py-1.5 text-[12px] font-semibold text-white">
              <CreditCard className="size-3.5" aria-hidden /> Pay with UPI
            </span>
          </div>
        </div>
      );
    case "event":
      return (
        <span
          className={cn(
            "self-center rounded-full px-3 py-1 text-[11px] font-semibold",
            step.tone === "pay" ? "bg-brand-500 text-white" : "bg-white/90 text-muted",
          )}
        >
          {step.text}
        </span>
      );
    case "agent":
      return (
        <div className="bubble-r max-w-[80%] self-end bg-bubble-out px-3.5 py-2 text-[13px] leading-snug shadow-sm">
          <span className="mb-0.5 block text-[10px] font-semibold text-brand-600">{step.by}</span>
          {step.text}
          <span className="ml-2 inline-flex items-center gap-0.5 align-bottom text-[10px] text-muted">
            10:44 <DoubleTick className="h-2.5 w-3.5 text-tick" />
          </span>
        </div>
      );
  }
}

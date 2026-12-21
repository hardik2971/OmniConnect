"use client";

import { useEffect, useState } from "react";
import { AnimatePresence, motion, useReducedMotion } from "framer-motion";
import {
  Bot,
  CalendarCheck,
  Check,
  Clock,
  CreditCard,
  Handshake,
  Heart,
  Inbox,
  Megaphone,
  MessageCircleHeart,
  PhoneCall,
  Send,
  ShoppingCart,
  Tag,
  Target,
  UserCheck,
  Workflow,
  Zap,
  type LucideIcon,
} from "lucide-react";
import { cn } from "@/lib/utils";
import { channels } from "@/content/channels";

type ModuleKey =
  | "inbox"
  | "ai"
  | "chatbots"
  | "campaigns"
  | "payments"
  | "crm"
  | "bookings"
  | "calls"
  | "ads"
  | "comments";

/** Platform modules on the orbit. x/y are the chip centre as a % of the square stage. */
const modules: { key: ModuleKey; label: string; icon: LucideIcon; x: number; y: number }[] = [
  { key: "inbox", label: "Shared inbox", icon: Inbox, x: 50, y: 5 },
  { key: "ai", label: "AI agent", icon: Bot, x: 88, y: 22 },
  { key: "chatbots", label: "Chatbots", icon: Workflow, x: 94, y: 41 },
  { key: "campaigns", label: "Campaigns", icon: Megaphone, x: 94, y: 59 },
  { key: "payments", label: "Payments", icon: CreditCard, x: 88, y: 78 },
  { key: "crm", label: "CRM pipeline", icon: Handshake, x: 50, y: 95 },
  { key: "bookings", label: "Bookings", icon: CalendarCheck, x: 12, y: 78 },
  { key: "calls", label: "Calls & IVR", icon: PhoneCall, x: 6, y: 59 },
  { key: "ads", label: "Meta ads", icon: Target, x: 6, y: 41 },
  { key: "comments", label: "Comment to DM", icon: MessageCircleHeart, x: 11, y: 22 },
];

type Step = { title: string; detail: string; icon: LucideIcon; module: ModuleKey };
type Recipe = { name: string; channel: string; steps: Step[] };

/** Each recipe is built only from features the product has. */
const recipes: Recipe[] = [
  {
    name: "Comments",
    channel: "Instagram",
    steps: [
      { title: "Comment says “price”", detail: "On your Instagram Reel", icon: MessageCircleHeart, module: "comments" },
      { title: "Like, reply and DM", detail: "Price list sent privately", icon: Heart, module: "comments" },
      { title: "AI agent answers", detail: "Sizes and stock from your knowledge", icon: Bot, module: "ai" },
      { title: "Tagged hot lead", detail: "Deal added to the pipeline", icon: Tag, module: "crm" },
      { title: "Paid ₹2,490 via UPI", detail: "Payment link in the chat", icon: CreditCard, module: "payments" },
    ],
  },
  {
    name: "Carts",
    channel: "Shopify",
    steps: [
      { title: "Cart left behind", detail: "Shopify store, 2 items", icon: ShoppingCart, module: "campaigns" },
      { title: "Wait 1 hour", detail: "Then check it again", icon: Clock, module: "chatbots" },
      { title: "WhatsApp reminder", detail: "Template with code SAVE10", icon: Send, module: "campaigns" },
      { title: "Customer replies", detail: "Lands in the shared inbox", icon: Inbox, module: "inbox" },
      { title: "Order paid", detail: "Order update sent on WhatsApp", icon: CreditCard, module: "payments" },
    ],
  },
  {
    name: "Ad leads",
    channel: "Meta ads",
    steps: [
      { title: "Click-to-WhatsApp ad", detail: "Chat opens from the ad", icon: Target, module: "ads" },
      { title: "Chatbot qualifies", detail: "Two questions, no typing", icon: Workflow, module: "chatbots" },
      { title: "Assigned to Arjun", detail: "Round-robin in Sales", icon: UserCheck, module: "inbox" },
      { title: "Booking link sent", detail: "Customer picks a free slot", icon: CalendarCheck, module: "bookings" },
      { title: "Follow-up call", detail: "Dialled from the thread", icon: PhoneCall, module: "calls" },
    ],
  },
];

const STEP_MS = 1150;
const HOLD_MS = 2600;

export function HeroPlatform() {
  const reduce = useReducedMotion();
  const [recipe, setRecipe] = useState(0);
  const [step, setStep] = useState(0);

  useEffect(() => {
    if (reduce) return;
    const last = recipes[recipe].steps.length - 1;
    const t = setTimeout(
      () => {
        if (step < last) setStep(step + 1);
        else {
          setRecipe((recipe + 1) % recipes.length);
          setStep(0);
        }
      },
      step < last ? STEP_MS : HOLD_MS,
    );
    return () => clearTimeout(t);
  }, [recipe, step, reduce]);

  const current = recipes[recipe];
  const shown = reduce ? current.steps.length - 1 : step;
  const activeModule = current.steps[shown].module;
  const active = modules.find((m) => m.key === activeModule)!;

  const pick = (i: number) => {
    setRecipe(i);
    setStep(0);
  };

  return (
    <div
      className="relative mx-auto w-full max-w-[38rem] sm:aspect-square"
      role="group"
      aria-label="OmniConnect automations running across the platform"
    >
      {/* Orbit art */}
      <div className="pointer-events-none absolute inset-0 hidden sm:block" aria-hidden>
        <div className="absolute inset-[22%] rounded-full bg-brand-500/25 blur-3xl" />
        <div className="absolute inset-[30%] translate-x-[18%] translate-y-[14%] rounded-full bg-volt-500/25 blur-3xl" />
        <svg viewBox="0 0 100 100" className="absolute inset-0 size-full overflow-visible">
          <defs>
            <linearGradient id="hp-ring" x1="0" y1="0" x2="1" y2="1">
              <stop offset="0" stopColor="var(--color-brand-300)" stopOpacity="0.55" />
              <stop offset="0.5" stopColor="white" stopOpacity="0.08" />
              <stop offset="1" stopColor="var(--color-volt-400)" stopOpacity="0.5" />
            </linearGradient>
            <radialGradient id="hp-beam">
              <stop offset="0" stopColor="var(--color-brand-300)" />
              <stop offset="1" stopColor="var(--color-brand-300)" stopOpacity="0" />
            </radialGradient>
          </defs>
          <circle cx="50" cy="50" r="45" fill="none" stroke="url(#hp-ring)" strokeWidth="0.25" />
          <circle cx="50" cy="50" r="37" fill="none" stroke="white" strokeOpacity="0.07" strokeWidth="0.2" strokeDasharray="0.6 1.6" />
          <circle cx="50" cy="50" r="49" fill="none" stroke="white" strokeOpacity="0.05" strokeWidth="0.15" />
          {/* Beam from the active module into the automation */}
          <motion.line
            key={active.key}
            x1={active.x}
            y1={active.y}
            x2="50"
            y2="50"
            stroke="var(--color-brand-300)"
            strokeWidth="0.35"
            strokeLinecap="round"
            strokeDasharray="1.2 1.4"
            initial={{ pathLength: 0, opacity: 0 }}
            animate={{ pathLength: 1, opacity: 0.9, strokeDashoffset: [0, -10] }}
            transition={{
              pathLength: { duration: 0.5, ease: "easeOut" },
              opacity: { duration: 0.3 },
              strokeDashoffset: { duration: 1.6, repeat: Infinity, ease: "linear" },
            }}
          />
          <circle cx={active.x} cy={active.y} r="5" fill="url(#hp-beam)" opacity="0.35" />
        </svg>
        {/* Channel sparks travelling the ring */}
        <div className="absolute inset-[13%] animate-[spin_48s_linear_infinite] motion-reduce:animate-none">
          {channels.map((c, i) => (
            <span key={c.key} className="absolute inset-0" style={{ transform: `rotate(${i * 45 + 20}deg)` }}>
              <span
                className="absolute top-0 left-1/2 size-2 -translate-x-1/2 -translate-y-1/2 rounded-full"
                style={{ backgroundColor: c.color, boxShadow: `0 0 12px 2px ${c.color}` }}
              />
            </span>
          ))}
        </div>
      </div>

      {/* Module chips */}
      <ul className="hidden sm:contents" aria-label="Platform modules">
        {modules.map((m) => {
          const on = m.key === activeModule;
          const Icon = m.icon;
          return (
            <li
              key={m.key}
              className="absolute z-10 -translate-x-1/2 -translate-y-1/2"
              style={{ left: `${m.x}%`, top: `${m.y}%` }}
            >
              <span
                className={cn(
                  "flex items-center gap-1.5 rounded-full border py-1.5 pr-3 pl-1.5 text-xs font-semibold whitespace-nowrap backdrop-blur-md transition-all duration-500",
                  on
                    ? "scale-110 border-brand-300/70 bg-lagoon-950/90 text-white shadow-[0_0_0_4px_rgb(116_227_191/0.12),0_10px_30px_-6px_rgb(16_163_127/0.7)]"
                    : "border-white/12 bg-white/[0.06] text-white/70",
                )}
              >
                <span
                  className={cn(
                    "flex size-6 items-center justify-center rounded-full transition-colors duration-500",
                    on ? "bg-brand-400 text-lagoon-950" : "bg-white/10 text-brand-300",
                  )}
                >
                  <Icon className="size-3.5" aria-hidden />
                </span>
                {m.label}
              </span>
            </li>
          );
        })}
      </ul>

      {/* Automation card */}
      <div className="relative z-20 sm:absolute sm:inset-x-[22.5%] sm:top-[15%] sm:bottom-[15%]">
        <div className="glass h-full rounded-[1.75rem] p-1.5 shadow-[0_40px_120px_-30px_rgb(0_0_0/0.7)]">
          <div className="flex h-full flex-col overflow-hidden rounded-[1.4rem] bg-white text-ink">
            <div className="flex items-center justify-between gap-2 border-b border-line px-4 pt-3.5 pb-3">
              <span className="flex items-center gap-2">
                <span className="flex size-7 items-center justify-center rounded-lg bg-gradient-to-br from-brand-400 to-volt-500 text-white">
                  <Zap className="size-3.5" aria-hidden />
                </span>
                <span className="leading-tight">
                  <span className="block font-display text-[0.92rem] font-semibold">Automations</span>
                  <span className="block text-[10.5px] text-muted">Runs on every channel</span>
                </span>
              </span>
              <span className="flex items-center gap-1.5 rounded-full bg-brand-100 px-2 py-0.5 text-[10.5px] font-semibold text-brand-600">
                <span className="relative flex size-1.5">
                  <span className="absolute inset-0 animate-ping rounded-full bg-brand-500 motion-reduce:animate-none" />
                  <span className="relative size-1.5 rounded-full bg-brand-500" />
                </span>
                Live
              </span>
            </div>

            <div className="flex gap-1 overflow-x-auto px-3 pt-3" role="tablist" aria-label="Example automations">
              {recipes.map((r, i) => (
                <button
                  key={r.name}
                  type="button"
                  role="tab"
                  aria-selected={i === recipe}
                  onClick={() => pick(i)}
                  className={cn(
                    "shrink-0 rounded-full px-2.5 py-1 text-[11px] font-semibold transition-colors",
                    i === recipe ? "bg-lagoon-900 text-white" : "bg-paper text-muted hover:text-ink",
                  )}
                >
                  {r.name}
                </button>
              ))}
            </div>

            <div className="relative flex-1 px-3 pt-3 pb-3">
              <AnimatePresence mode="wait" initial={false}>
                <motion.ol
                  key={recipe}
                  initial={{ opacity: 0, y: 8 }}
                  animate={{ opacity: 1, y: 0 }}
                  exit={{ opacity: 0, y: -8 }}
                  transition={{ duration: 0.3 }}
                  className="relative space-y-1.5"
                >
                  <span className="absolute top-4 bottom-4 left-[1.15rem] w-px bg-line" aria-hidden />
                  {current.steps.map((s, i) => {
                    const state = i < shown ? "done" : i === shown ? "active" : "next";
                    const Icon = s.icon;
                    return (
                      <li
                        key={s.title}
                        className={cn(
                          "relative flex items-center gap-2.5 rounded-xl px-1.5 py-1.5 transition-all duration-500",
                          state === "active" && "bg-brand-50 shadow-[inset_0_0_0_1px_rgb(16_163_127/0.25)]",
                          state === "next" && "opacity-40",
                        )}
                      >
                        <span
                          className={cn(
                            "relative flex size-7 shrink-0 items-center justify-center rounded-full transition-colors duration-500",
                            state === "done" && "bg-brand-500 text-white",
                            state === "active" && "bg-lagoon-900 text-brand-300",
                            state === "next" && "bg-paper text-muted ring-1 ring-line",
                          )}
                        >
                          {state === "done" ? <Check className="size-3.5" aria-hidden /> : <Icon className="size-3.5" aria-hidden />}
                          {state === "active" && (
                            <span className="absolute inset-0 animate-ping rounded-full bg-brand-400/40 motion-reduce:animate-none" aria-hidden />
                          )}
                        </span>
                        <span className="min-w-0 leading-tight">
                          <span className="block truncate text-[12.5px] font-semibold">{s.title}</span>
                          <span className="block truncate text-[11px] text-muted">{s.detail}</span>
                        </span>
                      </li>
                    );
                  })}
                </motion.ol>
              </AnimatePresence>
            </div>

            <div className="flex items-center justify-between border-t border-line bg-paper/70 px-4 py-2.5 text-[11px] text-muted">
              <span>
                Trigger: <span className="font-semibold text-ink">{current.channel}</span>
              </span>
              <span className="flex items-center gap-1 font-semibold text-brand-600">
                <Bot className="size-3" aria-hidden /> No one had to step in
              </span>
            </div>
          </div>
        </div>
      </div>

      {/* Small screens: modules as a row under the card */}
      <ul className="mt-5 flex flex-wrap justify-center gap-1.5 sm:hidden" aria-label="Platform modules">
        {modules.map((m) => (
          <li
            key={m.key}
            className={cn(
              "rounded-full border px-2.5 py-1 text-[11px] font-semibold",
              m.key === activeModule ? "border-brand-300/70 bg-brand-400 text-lagoon-950" : "border-white/15 text-white/70",
            )}
          >
            {m.label}
          </li>
        ))}
      </ul>
    </div>
  );
}

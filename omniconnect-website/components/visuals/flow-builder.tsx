"use client";

import { motion } from "framer-motion";
import { Bot, MousePointerClick, ShoppingBag, UserCheck, CheckCircle2, MessageSquareText } from "lucide-react";
import type { LucideIcon } from "lucide-react";
import { cn } from "@/lib/utils";

/**
 * Animated flow-builder canvas. Coordinates live in a 100 x 60 space so the
 * HTML nodes (percent-positioned) and SVG connectors line up at any width.
 */
type Node = {
  id: string;
  x: number;
  y: number;
  title: string;
  body: string;
  icon: LucideIcon;
  tone: "trigger" | "message" | "ai" | "action" | "end";
  chips?: string[];
};

const nodes: Node[] = [
  { id: "trigger", x: 11, y: 30, title: "Ad click", body: "Summer sale, Reels", icon: MousePointerClick, tone: "trigger" },
  { id: "ask", x: 37, y: 30, title: "Ask", body: "What brings you here?", icon: MessageSquareText, tone: "message", chips: ["Shop", "My order"] },
  { id: "catalog", x: 64, y: 12, title: "Send catalogue", body: "8 products, in stock", icon: ShoppingBag, tone: "action" },
  { id: "ai", x: 64, y: 48, title: "AI agent", body: "Look up order status", icon: Bot, tone: "ai" },
  { id: "assign", x: 89, y: 12, title: "Assign to sales", body: "Round-robin", icon: UserCheck, tone: "end" },
  { id: "resolved", x: 89, y: 48, title: "Resolved", body: "CSAT sent", icon: CheckCircle2, tone: "end" },
];

const edges = [
  { d: "M 19 30 C 25 30, 24 30, 29 30", delay: 0.35 },
  { d: "M 45 28 C 52 28, 50 12, 56 12", delay: 0.7 },
  { d: "M 45 32 C 52 32, 50 48, 56 48", delay: 0.75 },
  { d: "M 72 12 C 76 12, 77 12, 81 12", delay: 1.05 },
  { d: "M 72 48 C 76 48, 77 48, 81 48", delay: 1.1 },
];

const tones: Record<Node["tone"], string> = {
  trigger: "bg-lagoon-800 text-white border-lagoon-700",
  message: "bg-white text-ink border-line",
  ai: "bg-volt-500 text-white border-volt-400",
  action: "bg-white text-ink border-line",
  end: "bg-brand-50 text-ink border-brand-100",
};

export function FlowBuilder({ className }: { className?: string }) {
  return (
    <div
      role="img"
      aria-label="A chatbot flow: an ad click asks what the visitor needs, then either sends the catalogue and assigns sales, or lets the AI agent resolve an order question."
      className={cn(
        "relative aspect-[5/3] w-full overflow-hidden rounded-[1.75rem] border border-line bg-white",
        "[background-image:radial-gradient(circle,rgb(12_29_25/0.12)_1px,transparent_1px)] [background-size:22px_22px]",
        className,
      )}
    >
      <svg viewBox="0 0 100 60" preserveAspectRatio="none" className="absolute inset-0 size-full" aria-hidden>
        {edges.map((e) => (
          <g key={e.d}>
            <motion.path
              d={e.d}
              fill="none"
              stroke="#b7cbc4"
              strokeWidth={1.6}
              vectorEffect="non-scaling-stroke"
              strokeLinecap="round"
              initial={{ pathLength: 0 }}
              whileInView={{ pathLength: 1 }}
              viewport={{ once: true, margin: "-15%" }}
              transition={{ duration: 0.6, delay: e.delay, ease: "easeInOut" }}
            />
            <motion.g
              initial={{ opacity: 0 }}
              whileInView={{ opacity: 1 }}
              viewport={{ once: true, margin: "-15%" }}
              transition={{ delay: e.delay + 0.7 }}
            >
              <path
                d={e.d}
                pathLength={100}
                fill="none"
                stroke="#10a37f"
                strokeWidth={2}
                vectorEffect="non-scaling-stroke"
                strokeLinecap="round"
                className="flow-dash"
              />
            </motion.g>
          </g>
        ))}
      </svg>

      {nodes.map((n, i) => {
        const Icon = n.icon;
        return (
          <motion.div
            key={n.id}
            className="absolute w-[22%] -translate-x-1/2 -translate-y-1/2 sm:w-[17%]"
            style={{ left: `${n.x}%`, top: `${(n.y / 60) * 100}%` }}
            initial={{ opacity: 0, scale: 0.85 }}
            whileInView={{ opacity: 1, scale: 1 }}
            viewport={{ once: true, margin: "-15%" }}
            transition={{ duration: 0.45, delay: i * 0.16, ease: [0.22, 1, 0.36, 1] }}
          >
            <div className={cn("rounded-xl border p-1.5 shadow-[0_10px_30px_-14px_rgb(5_43_38/0.45)] sm:rounded-2xl sm:p-2.5", tones[n.tone])}>
              <div className="flex items-center gap-1.5">
                <Icon className="size-3 shrink-0 sm:size-4" aria-hidden />
                <span className="truncate text-[9px] font-semibold sm:text-[13px]">{n.title}</span>
              </div>
              <p className={cn("mt-0.5 hidden text-[11px] leading-snug sm:block", n.tone === "trigger" || n.tone === "ai" ? "text-white/75" : "text-muted")}>
                {n.body}
              </p>
              {n.chips && (
                <div className="mt-1.5 hidden gap-1 sm:flex">
                  {n.chips.map((c) => (
                    <span key={c} className="rounded-md bg-brand-50 px-1.5 py-0.5 text-[10px] font-semibold text-brand-600">
                      {c}
                    </span>
                  ))}
                </div>
              )}
            </div>
          </motion.div>
        );
      })}

      <div className="absolute left-3 top-3 flex items-center gap-2 rounded-full border border-line bg-white/90 px-3 py-1 text-[11px] font-semibold text-muted backdrop-blur">
        <span className="relative flex size-2">
          <span className="absolute inset-0 animate-pulse-ring rounded-full bg-brand-400" />
          <span className="relative size-2 rounded-full bg-brand-500" />
        </span>
        Live: 1,284 runs today
      </div>
    </div>
  );
}

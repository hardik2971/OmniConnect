"use client";

import Link from "next/link";
import { useState } from "react";
import { AnimatePresence, motion } from "framer-motion";
import { plans } from "@/content/plans";
import { getSignupUrl } from "@/lib/site";
import { buttonClass } from "@/components/ui/button";
import { DoubleTick } from "@/components/ui/icons";
import { cn, formatINR } from "@/lib/utils";

type Cycle = "monthly" | "yearly";

export function PricingCards({ refName = "pricing" }: { refName?: string }) {
  const [cycle, setCycle] = useState<Cycle>("yearly");

  return (
    <div>
      <div className="flex flex-col items-center gap-3">
        <div role="radiogroup" aria-label="Billing cycle" className="relative inline-flex rounded-full border border-line bg-white p-1 shadow-sm">
          {(["monthly", "yearly"] as const).map((c) => (
            <button
              key={c}
              type="button"
              role="radio"
              aria-checked={cycle === c}
              onClick={() => setCycle(c)}
              className={cn(
                "relative z-10 rounded-full px-5 py-2 text-sm font-semibold transition-colors",
                cycle === c ? "text-white" : "text-muted hover:text-ink",
              )}
            >
              {cycle === c && (
                <motion.span
                  layoutId="cycle-pill"
                  className="absolute inset-0 -z-10 rounded-full bg-lagoon-900"
                  transition={{ type: "spring", stiffness: 420, damping: 34 }}
                />
              )}
              {c === "monthly" ? "Monthly" : "Yearly"}
            </button>
          ))}
        </div>
        <p className="text-sm text-muted">
          Yearly billing saves <span className="font-semibold text-brand-600">20%</span>. Prices exclude GST and Meta charges.
        </p>
      </div>

      <div className="mt-12 grid gap-5 md:grid-cols-2 xl:grid-cols-4">
        {plans.map((plan) => {
          const price = cycle === "monthly" ? plan.monthly : plan.yearly;
          const dark = plan.highlight;
          return (
            <div
              key={plan.id}
              className={cn(
                "bubble relative flex flex-col p-7",
                dark ? "lagoon grain text-white shadow-[0_30px_80px_-30px_rgb(5_43_38/0.7)] xl:-my-3 xl:py-10" : "border border-line bg-white",
              )}
            >
              {dark && (
                <span className="absolute right-6 top-6 rounded-full bg-volt-500 px-3 py-1 text-xs font-semibold text-white">Most popular</span>
              )}
              <h3 className="text-2xl font-semibold">{plan.name}</h3>
              <p className={cn("mt-2 min-h-[3rem] text-sm leading-relaxed", dark ? "text-white/70" : "text-muted")}>{plan.blurb}</p>

              <div className="mt-6 flex h-16 items-end gap-1" aria-live="polite">
                {price === null ? (
                  <span className="font-display text-4xl font-semibold">Custom</span>
                ) : (
                  <>
                    <span className="font-display text-2xl font-semibold">₹</span>
                    <span className="relative inline-flex overflow-hidden">
                      <AnimatePresence mode="popLayout" initial={false}>
                        <motion.span
                          key={`${plan.id}-${cycle}`}
                          initial={{ y: "70%", opacity: 0 }}
                          animate={{ y: 0, opacity: 1 }}
                          exit={{ y: "-70%", opacity: 0 }}
                          transition={{ duration: 0.35, ease: [0.22, 1, 0.36, 1] }}
                          className="font-display text-5xl leading-none font-semibold tabular-nums"
                        >
                          {formatINR(price)}
                        </motion.span>
                      </AnimatePresence>
                    </span>
                    <span className={cn("mb-1 text-sm", dark ? "text-white/65" : "text-muted")}>/month</span>
                  </>
                )}
              </div>
              <p className={cn("mt-1 h-5 text-xs", dark ? "text-white/60" : "text-muted")}>
                {price === null ? "Volume pricing and annual contracts" : cycle === "yearly" ? `Billed ₹${formatINR(price * 12)} yearly` : "Billed monthly, cancel any time"}
              </p>

              <Link
                href={
                  plan.cta.type === "sales"
                    ? "/contact-sales"
                    : getSignupUrl({ plan: plan.id, cycle, ref: refName })
                }
                className={buttonClass(dark ? "light" : plan.cta.type === "sales" ? "outline" : "primary", "md", "mt-6 w-full")}
              >
                {plan.cta.label}
              </Link>

              <p className={cn("mt-7 text-sm font-semibold", dark ? "text-white" : "text-ink")}>{plan.seats}</p>
              <ul className="mt-4 space-y-2.5 text-sm">
                {plan.features.map((f) => (
                  <li key={f} className="flex gap-2.5">
                    <DoubleTick className={cn("mt-1 h-2.5 w-4 shrink-0", dark ? "text-brand-300" : "text-tick")} />
                    <span className={dark ? "text-white/85" : "text-ink/80"}>{f}</span>
                  </li>
                ))}
              </ul>
            </div>
          );
        })}
      </div>
    </div>
  );
}

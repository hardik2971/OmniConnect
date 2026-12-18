"use client";

import Link from "next/link";
import { useState } from "react";
import { AnimatePresence, motion } from "framer-motion";
import { currencies, formatPrice, plan, type Currency, type Cycle } from "@/content/plans";
import { getSignupUrl } from "@/lib/site";
import { buttonClass } from "@/components/ui/button";
import { DoubleTick } from "@/components/ui/icons";
import { cn } from "@/lib/utils";

function Toggle<T extends string>({
  label,
  options,
  value,
  onChange,
  pillId,
}: {
  label: string;
  options: { id: T; label: string }[];
  value: T;
  onChange: (v: T) => void;
  pillId: string;
}) {
  return (
    <div role="radiogroup" aria-label={label} className="relative inline-flex rounded-full border border-line bg-white p-1 shadow-sm">
      {options.map((o) => (
        <button
          key={o.id}
          type="button"
          role="radio"
          aria-checked={value === o.id}
          onClick={() => onChange(o.id)}
          className={cn(
            "relative z-10 rounded-full px-5 py-2 text-sm font-semibold transition-colors",
            value === o.id ? "text-white" : "text-muted hover:text-ink",
          )}
        >
          {value === o.id && (
            <motion.span
              layoutId={pillId}
              className="absolute inset-0 -z-10 rounded-full bg-lagoon-900"
              transition={{ type: "spring", stiffness: 420, damping: 34 }}
            />
          )}
          {o.label}
        </button>
      ))}
    </div>
  );
}

export function PricingCards({ refName = "pricing" }: { refName?: string }) {
  const [cycle, setCycle] = useState<Cycle>("yearly");
  const [currency, setCurrency] = useState<Currency>("USD");

  const cur = currencies.find((c) => c.id === currency)!;
  const price = plan.prices[currency][cycle];

  return (
    <div>
      <div className="flex flex-col items-center gap-3">
        <div className="flex flex-wrap justify-center gap-3">
          <Toggle
            label="Billing cycle"
            pillId="cycle-pill"
            value={cycle}
            onChange={setCycle}
            options={[
              { id: "monthly", label: "Monthly" },
              { id: "yearly", label: "Yearly" },
            ]}
          />
          <Toggle label="Currency" pillId="currency-pill" value={currency} onChange={setCurrency} options={currencies.map((c) => ({ id: c.id, label: c.id }))} />
        </div>
        <p className="text-center text-sm text-muted">
          Yearly billing gets you <span className="font-semibold text-brand-600">about two months free</span>. {cur.note} Meta&apos;s messaging charges are billed by Meta.
        </p>
      </div>

      <div className="mx-auto mt-12 grid max-w-5xl gap-5 lg:grid-cols-[1.35fr_1fr]">
        <div className="bubble lagoon grain relative flex flex-col p-7 text-white shadow-[0_30px_80px_-30px_rgb(5_43_38/0.7)] sm:p-10">
          <span className="absolute right-6 top-6 rounded-full bg-volt-500 px-3 py-1 text-xs font-semibold text-white">Every feature included</span>
          <h3 className="text-2xl font-semibold">{plan.name}</h3>
          <p className="mt-2 max-w-md text-sm leading-relaxed text-white/70">{plan.blurb}</p>

          <div className="mt-6 flex h-16 items-end gap-1" aria-live="polite">
            <span className="font-display text-2xl font-semibold">{cur.symbol}</span>
            <span className="relative inline-flex overflow-hidden">
              <AnimatePresence mode="popLayout" initial={false}>
                <motion.span
                  key={`${currency}-${cycle}`}
                  initial={{ y: "70%", opacity: 0 }}
                  animate={{ y: 0, opacity: 1 }}
                  exit={{ y: "-70%", opacity: 0 }}
                  transition={{ duration: 0.35, ease: [0.22, 1, 0.36, 1] }}
                  className="font-display text-5xl leading-none font-semibold tabular-nums"
                >
                  {formatPrice(price, currency)}
                </motion.span>
              </AnimatePresence>
            </span>
            <span className="mb-1 text-sm text-white/65">{cycle === "monthly" ? "/month" : "/year"}</span>
          </div>
          <p className="mt-1 h-5 text-xs text-white/60">
            {cycle === "yearly" ? "Billed once a year in advance" : "Billed every month"}
          </p>

          <Link href={getSignupUrl({ plan: plan.id, cycle, ref: refName })} className={buttonClass("light", "md", "mt-6 w-full sm:w-auto sm:self-start")}>
            {plan.cta.label}
          </Link>
          <p className="mt-3 text-xs text-white/60">14 days free, no card required.</p>

          <p className="mt-7 text-sm font-semibold">{plan.seats}</p>
          <ul className="mt-4 grid gap-x-6 gap-y-2.5 text-sm sm:grid-cols-2">
            {plan.features.map((f) => (
              <li key={f} className="flex gap-2.5">
                <DoubleTick className="mt-1 h-2.5 w-4 shrink-0 text-brand-300" />
                <span className="text-white/85">{f}</span>
              </li>
            ))}
          </ul>
        </div>

        <div className="bubble flex flex-col border border-line bg-white p-7 sm:p-10">
          <h3 className="text-2xl font-semibold">Enterprise</h3>
          <p className="mt-1 font-display text-lg font-semibold text-brand-600">Talk to sales</p>
          <p className="mt-2 text-sm leading-relaxed text-muted">
            Rolling OmniConnect out across several teams, need higher monthly allowances, or moving from another provider? We&apos;ll work out the right setup with you.
          </p>
          <ul className="mt-6 space-y-2.5 text-sm">
            {["A live walkthrough with your use cases", "Higher allowances for AI, automation and API calls", "Help moving your number to the Cloud API", "Answers on security, roles and billing"].map((f) => (
              <li key={f} className="flex gap-2.5">
                <DoubleTick className="mt-1 h-2.5 w-4 shrink-0 text-tick" />
                <span className="text-ink/80">{f}</span>
              </li>
            ))}
          </ul>
          <div className="mt-auto pt-8">
            <Link href="/contact-sales" className={buttonClass("outline", "md", "w-full")}>
              Contact sales
            </Link>
          </div>
        </div>
      </div>
    </div>
  );
}

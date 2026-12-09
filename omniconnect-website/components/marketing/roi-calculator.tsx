"use client";

import Link from "next/link";
import { useEffect, useId, useState } from "react";
import { motion, useSpring, useTransform } from "framer-motion";
import { getSignupUrl } from "@/lib/site";
import { buttonClass } from "@/components/ui/button";
import { formatINR } from "@/lib/utils";
import { plan } from "@/content/plans";

/** Model assumptions, shown to the user below the results. */
const ASSUMPTIONS = {
  conversionLift: 0.25, // relative lift from faster, conversational follow-up
  aiDeflection: 0.4, // share of support chats resolved without an agent
  agentTimeFreed: 0.3, // share of agent cost freed by deflection + automation
  planCost: plan.prices.INR.monthly, // Pro plan, monthly billing in India
  metaCostPerLead: 2.5, // ≈ template messages per lead per month, at marketing rates
};

function Money({ value, className }: { value: number; className?: string }) {
  const spring = useSpring(value, { stiffness: 90, damping: 20 });
  const text = useTransform(spring, (v) => `₹${formatINR(Math.max(0, Math.round(v)))}`);
  useEffect(() => {
    spring.set(value);
  }, [spring, value]);
  return <motion.span className={className}>{text}</motion.span>;
}

function Slider({
  label,
  value,
  min,
  max,
  step,
  onChange,
  format,
}: {
  label: string;
  value: number;
  min: number;
  max: number;
  step: number;
  onChange: (v: number) => void;
  format: (v: number) => string;
}) {
  const id = useId();
  const pct = ((value - min) / (max - min)) * 100;
  return (
    <div>
      <div className="flex items-baseline justify-between gap-4">
        <label htmlFor={id} className="font-medium">
          {label}
        </label>
        <output htmlFor={id} className="font-display text-lg font-semibold tabular-nums">
          {format(value)}
        </output>
      </div>
      <input
        id={id}
        type="range"
        min={min}
        max={max}
        step={step}
        value={value}
        onChange={(e) => onChange(Number(e.target.value))}
        className="mt-3 h-2 w-full cursor-pointer appearance-none rounded-full bg-line accent-brand-500 [&::-webkit-slider-thumb]:size-5 [&::-webkit-slider-thumb]:appearance-none [&::-webkit-slider-thumb]:rounded-full [&::-webkit-slider-thumb]:border-4 [&::-webkit-slider-thumb]:border-white [&::-webkit-slider-thumb]:bg-brand-500 [&::-webkit-slider-thumb]:shadow-md"
        style={{ background: `linear-gradient(90deg, var(--color-brand-500) ${pct}%, var(--color-line) ${pct}%)` }}
      />
    </div>
  );
}

export function RoiCalculator() {
  const [leads, setLeads] = useState(2000);
  const [conversion, setConversion] = useState(3);
  const [aov, setAov] = useState(2500);
  const [agents, setAgents] = useState(5);
  const [agentCost, setAgentCost] = useState(30000);

  const baseRevenue = leads * (conversion / 100) * aov;
  const extraRevenue = baseRevenue * ASSUMPTIONS.conversionLift;
  const supportSavings = agents * agentCost * ASSUMPTIONS.agentTimeFreed;
  const cost = ASSUMPTIONS.planCost + leads * ASSUMPTIONS.metaCostPerLead;
  const net = extraRevenue + supportSavings - cost;
  const roi = cost > 0 ? (extraRevenue + supportSavings) / cost : 0;

  return (
    <div className="grid gap-6 lg:grid-cols-[1.1fr_1fr]">
      <form className="bubble space-y-8 border border-line bg-white p-7 sm:p-10" onSubmit={(e) => e.preventDefault()} aria-label="Your numbers">
        <h2 className="text-2xl font-semibold">Your numbers</h2>
        <Slider label="Leads or enquiries per month" value={leads} min={100} max={20000} step={100} onChange={setLeads} format={(v) => formatINR(v)} />
        <Slider label="Current conversion rate" value={conversion} min={0.5} max={20} step={0.5} onChange={setConversion} format={(v) => `${v}%`} />
        <Slider label="Average order or deal value" value={aov} min={200} max={100000} step={100} onChange={setAov} format={(v) => `₹${formatINR(v)}`} />
        <Slider label="Support agents" value={agents} min={1} max={100} step={1} onChange={setAgents} format={(v) => String(v)} />
        <Slider label="Monthly cost per agent" value={agentCost} min={10000} max={100000} step={1000} onChange={setAgentCost} format={(v) => `₹${formatINR(v)}`} />
      </form>

      <div className="lagoon grain bubble flex flex-col p-7 sm:p-10" aria-live="polite">
        <h2 className="text-2xl font-semibold">Estimated monthly impact</h2>
        <dl className="mt-8 space-y-6">
          <div className="flex flex-col-reverse">
            <dt className="text-white/65">Additional revenue from faster, conversational follow-up</dt>
            <dd className="font-display text-4xl font-semibold">
              <Money value={extraRevenue} />
            </dd>
          </div>
          <div className="flex flex-col-reverse">
            <dt className="text-white/65">Support time freed by AI and automation</dt>
            <dd className="font-display text-4xl font-semibold">
              <Money value={supportSavings} />
            </dd>
          </div>
          <div className="flex flex-col-reverse border-t border-white/15 pt-6">
            <dt className="text-white/65">Net gain after OmniConnect and Meta charges</dt>
            <dd className="font-display text-5xl font-semibold text-brand-300 sm:text-6xl">
              <Money value={net} />
            </dd>
          </div>
        </dl>
        <p className="mt-6 inline-flex w-fit rounded-full bg-white/10 px-4 py-2 text-sm">
          About <span className="mx-1 font-semibold text-white">{roi.toFixed(1)}x</span> return on spend
        </p>
        <div className="mt-auto flex flex-wrap gap-3 pt-10">
          <Link href={getSignupUrl({ plan: plan.id, cycle: "monthly", ref: "roi-calculator" })} className={buttonClass("light", "md")}>
            Start free trial
          </Link>
          <Link href="/book-a-demo" className={buttonClass("outline-light", "md")}>
            Review it with an expert
          </Link>
        </div>
      </div>

      <p className="text-sm leading-relaxed text-muted lg:col-span-2">
        Assumptions: a {ASSUMPTIONS.conversionLift * 100}% relative lift in conversion from instant WhatsApp replies and follow-ups;{" "}
        {ASSUMPTIONS.aiDeflection * 100}% of support chats resolved by AI, freeing about {ASSUMPTIONS.agentTimeFreed * 100}% of agent time; the {plan.name} plan at
        ₹{formatINR(ASSUMPTIONS.planCost)} a month plus about ₹{ASSUMPTIONS.metaCostPerLead} of Meta charges per lead. These are estimates based on customer
        medians, not a guarantee.
      </p>
    </div>
  );
}

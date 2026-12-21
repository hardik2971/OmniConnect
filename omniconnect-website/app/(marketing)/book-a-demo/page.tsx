import type { Metadata } from "next";
import { Bot, CalendarCheck, Clock3, Inbox, Mail, Megaphone, PhoneCall, ShieldCheck, Sparkles } from "lucide-react";
import { buildMetadata } from "@/lib/seo";
import { site } from "@/lib/site";
import { PageHero } from "@/components/marketing/page-hero";
import { BookDemoForm } from "@/components/forms/book-demo-form";
import { Section } from "@/components/ui/section";
import { Reveal } from "@/components/ui/reveal";

export const metadata: Metadata = buildMetadata({
  title: "Book a demo",
  description: "Book a 30-minute OmniConnect demo tailored to your team. See the inbox, campaigns, chatbots, calling and integrations working with your use case.",
  path: "/book-a-demo",
});

/** The agenda is a real sequence, so it is numbered. */
const agenda = [
  "Your goals and current WhatsApp setup",
  "A live walkthrough tailored to your use case",
  "Pricing for your volume and a rollout plan",
];

const highlights = [
  { icon: Inbox, title: "Shared team inbox", body: "Assignment, notes, tags and business hours on one WhatsApp number." },
  { icon: Megaphone, title: "Broadcast campaigns", body: "Approved templates, segments and delivery analytics." },
  { icon: Bot, title: "Chatbots and AI agent", body: "No-code flows that hand off to people with context." },
  { icon: PhoneCall, title: "WhatsApp calling", body: "Answer and place calls from the browser." },
];

const facts = [
  { icon: Clock3, value: "30 min", label: "Live session" },
  { icon: CalendarCheck, value: "< 4 hrs", label: "Slot confirmed" },
  { icon: ShieldCheck, value: "Free", label: "No commitment" },
];

export default function BookDemoPage() {
  return (
    <>
      <PageHero
        compact
        crumbs={[{ name: "Book a demo", path: "/book-a-demo" }]}
        title="See OmniConnect working for your team, in 30 minutes"
        subtitle="Pick a time and tell us what matters. We'll tailor the demo to your channels, volume and tools."
      >
        <ol className="mt-10 grid gap-3 sm:grid-cols-3">
          {agenda.map((a, i) => (
            <li key={a} className="glass flex items-start gap-3 rounded-2xl p-4 text-sm text-white/85">
              <span className="grid size-8 shrink-0 place-items-center rounded-full bg-brand-300/15 font-display text-base font-semibold text-brand-300">
                {i + 1}
              </span>
              <p className="pt-1">{a}</p>
            </li>
          ))}
        </ol>
      </PageHero>

      <Section>
        <div className="grid items-start gap-10 lg:grid-cols-[minmax(0,1.6fr)_minmax(0,1fr)] xl:gap-14">
          {/* Form */}
          <Reveal>
            <div className="mb-6 flex flex-wrap items-end justify-between gap-3">
              <div>
                <p className="inline-flex items-center gap-1.5 rounded-full bg-brand-50 px-3 py-1 text-xs font-semibold uppercase tracking-wide text-brand-600">
                  <Sparkles className="size-3.5" aria-hidden /> Personal walkthrough
                </p>
                <h2 className="mt-3 text-2xl font-semibold sm:text-3xl">Book your demo</h2>
              </div>
              <p className="text-sm text-muted">Takes under a minute. No credit card.</p>
            </div>
            <BookDemoForm />
          </Reveal>

          {/* Context */}
          <aside className="space-y-6 lg:sticky lg:top-28">
            <Reveal delay={0.05}>
              <div className="bubble relative overflow-hidden bg-lagoon-900 p-7 text-white">
                <div aria-hidden className="pointer-events-none absolute -right-16 -top-16 size-48 rounded-full bg-brand-500/25 blur-3xl" />
                <h2 className="relative text-xl font-semibold">What you&apos;ll see</h2>
                <ul className="relative mt-5 space-y-4">
                  {highlights.map(({ icon: Icon, title, body }) => (
                    <li key={title} className="flex gap-3.5">
                      <span className="grid size-10 shrink-0 place-items-center rounded-xl bg-white/10 text-brand-300">
                        <Icon className="size-5" aria-hidden />
                      </span>
                      <span>
                        <span className="block font-semibold">{title}</span>
                        <span className="block text-sm text-white/70">{body}</span>
                      </span>
                    </li>
                  ))}
                </ul>
                <dl className="relative mt-7 grid grid-cols-3 gap-2 border-t border-white/10 pt-6">
                  {facts.map(({ icon: Icon, value, label }) => (
                    <div key={label} className="flex flex-col-reverse rounded-2xl bg-white/5 px-2 py-3 text-center">
                      <dt className="text-xs text-white/60">{label}</dt>
                      <dd className="mt-1.5 font-display text-lg font-semibold">{value}</dd>
                      <Icon className="mx-auto size-4 text-brand-300" aria-hidden />
                    </div>
                  ))}
                </dl>
              </div>
            </Reveal>

            <Reveal delay={0.1}>
              <div className="rounded-3xl border border-dashed border-line p-6">
                <p className="font-semibold">Prefer to talk right away?</p>
                <ul className="mt-3 space-y-1 text-sm text-ink/85">
                  <li>
                    <a href={`mailto:${site.salesEmail}`} className="inline-flex min-h-10 items-center gap-2.5 break-all hover:text-brand-600">
                      <Mail className="size-4 text-brand-600" aria-hidden /> {site.salesEmail}
                    </a>
                  </li>
                  {site.phone && (
                    <li>
                      <a href={`tel:${site.phone.replace(/\s/g, "")}`} className="inline-flex min-h-10 items-center gap-2.5 hover:text-brand-600">
                        <PhoneCall className="size-4 text-brand-600" aria-hidden /> {site.phone}
                      </a>
                    </li>
                  )}
                </ul>
              </div>
            </Reveal>
          </aside>
        </div>
      </Section>
    </>
  );
}

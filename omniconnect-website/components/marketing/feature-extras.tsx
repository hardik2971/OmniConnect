import Link from "next/link";
import { Check, Minus } from "lucide-react";
import { chatbotTemplates } from "@/content/resources";
import { Section, SectionHeader } from "@/components/ui/section";
import { Reveal } from "@/components/ui/reveal";
import { HeroChat } from "@/components/visuals/hero-chat";
import { cn } from "@/lib/utils";

/** Bespoke sections appended to dedicated feature pages. */

export function InboxConversationDemo() {
  return (
    <Section tone="white">
      <div className="grid items-center gap-14 lg:grid-cols-[0.8fr_1.2fr]">
        <SectionHeader
          title="Watch one conversation go from ad click to paid order"
          lead="The AI agent answers first, the customer pays in the chat and the order is assigned to a person for the personal touch. Your team sees all of it in one thread."
        />
        <div className="lagoon bubble p-4 sm:p-8">
          <HeroChat />
        </div>
      </div>
    </Section>
  );
}

export function SegmentExamples() {
  const segments = [
    { name: "Bought in the last 90 days, not in the last 30", size: "12,480 contacts" },
    { name: "Clicked a Diwali campaign, didn't order", size: "3,912 contacts" },
    { name: "Came from Instagram, city is Mumbai or Pune", size: "5,206 contacts" },
    { name: "Spent over ₹10,000 lifetime, tagged VIP", size: "842 contacts" },
  ];
  return (
    <Section tone="white">
      <div className="grid gap-12 lg:grid-cols-[1fr_1.2fr]">
        <SectionHeader title="Audiences that rebuild themselves before every send" lead="Combine tags, attributes, orders and chat activity. Segments refresh automatically, so a campaign scheduled for next week still reaches the right people." />
        <ul className="space-y-3">
          {segments.map((s, i) => (
            <Reveal as="li" key={s.name} delay={i * 0.07} className="bubble flex flex-wrap items-center justify-between gap-3 border border-line bg-paper px-6 py-5">
              <span className="font-medium">{s.name}</span>
              <span className="rounded-full bg-brand-100 px-3 py-1 text-sm font-semibold text-brand-600">{s.size}</span>
            </Reveal>
          ))}
        </ul>
      </div>
    </Section>
  );
}

export function HandoffRules() {
  const rules = [
    "The customer asks for a person, in any wording or language",
    "Confidence falls below the threshold you set",
    "The topic is on your escalation list, like refunds above ₹5,000",
    "Sentiment turns negative across two messages",
    "The contact is tagged VIP or has an open high-value deal",
  ];
  return (
    <Section tone="white">
      <div className="grid gap-12 lg:grid-cols-[1fr_1.2fr]">
        <SectionHeader title="You decide when the AI steps aside" lead="Handoff triggers are rules you control. When one fires, the chat goes to the right team with a summary attached, so nobody asks the customer to repeat themselves." />
        <ul className="divide-y divide-line border-y border-line">
          {rules.map((r) => (
            <li key={r} className="flex items-center gap-4 py-4 text-lg">
              <span className="size-2.5 shrink-0 rounded-full bg-volt-500" aria-hidden />
              {r}
            </li>
          ))}
        </ul>
      </div>
    </Section>
  );
}

export function TemplateStrip() {
  return (
    <Section tone="white">
      <div className="flex flex-wrap items-end justify-between gap-6">
        <SectionHeader title="Start from a template, not a blank canvas" lead="Every template is a working flow you can edit block by block." />
        <Link href="/resources/chatbot-library" className="inline-flex min-h-10 items-center font-semibold text-brand-600 underline-offset-4 hover:underline">
          Open the chatbot library
        </Link>
      </div>
      <div className="mt-12 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
        {chatbotTemplates.slice(0, 6).map((t, i) => (
          <Reveal key={t.name} delay={(i % 3) * 0.06} className="bubble border border-line bg-paper p-6">
            <t.icon className="size-5 text-brand-600" aria-hidden />
            <h3 className="mt-4 text-lg font-semibold">{t.name}</h3>
            <p className="mt-1 text-[0.95rem] leading-relaxed text-muted">{t.description}</p>
          </Reveal>
        ))}
      </div>
    </Section>
  );
}

export function ApiVsApp() {
  const rows: [string, boolean | string, boolean | string][] = [
    ["Agents on one number", "1 phone + 4 devices", "Unlimited"],
    ["Broadcasts to opted-in lists", "256 per list", "Unlimited, by segment"],
    ["Chatbots and automation", false, true],
    ["CRM and store integrations", false, true],
    ["Green-tick eligibility", false, true],
    ["Click-to-WhatsApp ad attribution", "Basic", "Full, per ad"],
  ];
  const cell = (v: boolean | string) =>
    v === true ? <Check className="mx-auto size-5 text-brand-500" aria-label="Yes" /> : v === false ? <Minus className="mx-auto size-5 text-ink/25" aria-label="No" /> : <span className="text-sm">{v}</span>;
  return (
    <Section tone="white">
      <SectionHeader title="WhatsApp Business app vs the API with OmniConnect" lead="The app is perfect for one person. The API is how teams work." />
      <div className="mt-12 overflow-x-auto rounded-[1.75rem] border border-line">
        <table className="w-full min-w-[560px] text-left">
          <caption className="sr-only">WhatsApp Business app compared with the WhatsApp Business API on OmniConnect</caption>
          <thead>
            <tr className="border-b border-line bg-paper">
              <th scope="col" className="p-5 text-sm font-semibold text-muted">Capability</th>
              <th scope="col" className="p-5 text-center font-display font-semibold">Business app</th>
              <th scope="col" className="bg-brand-50 p-5 text-center font-display font-semibold">API + OmniConnect</th>
            </tr>
          </thead>
          <tbody>
            {rows.map(([label, a, b]) => (
              <tr key={label} className="border-t border-line/70">
                <th scope="row" className="px-5 py-4 font-normal">{label}</th>
                <td className="px-5 py-4 text-center">{cell(a)}</td>
                <td className="bg-brand-50/60 px-5 py-4 text-center font-medium">{cell(b)}</td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
    </Section>
  );
}

export function CallFlow() {
  const steps = [
    { title: "Customer taps call", body: "From your profile, a chat, or a call button in a template." },
    { title: "OmniConnect routes it", body: "The chat owner rings first, then the team after 20 seconds." },
    { title: "Agent answers in the browser", body: "With the customer's chat history and orders on screen." },
    { title: "Call is logged", body: "Duration, notes and recording land in the conversation timeline." },
  ];
  return (
    <Section tone="white">
      <SectionHeader title="What happens when a customer calls" />
      <ol className="mt-12 grid gap-4 md:grid-cols-4">
        {steps.map((s, i) => (
          <Reveal as="li" key={s.title} delay={i * 0.08} className="bubble border border-line bg-paper p-6">
            <span className="font-display text-sm font-semibold text-brand-600">Step {i + 1}</span>
            <h3 className="mt-3 text-lg font-semibold">{s.title}</h3>
            <p className="mt-1 text-[0.95rem] text-muted">{s.body}</p>
          </Reveal>
        ))}
      </ol>
    </Section>
  );
}

export function CtwaFunnel() {
  const stages = [
    { label: "Ad clicks", value: 10000, w: 100 },
    { label: "Conversations started", value: 7400, w: 74 },
    { label: "Qualified by the flow", value: 3100, w: 31 },
    { label: "Sales conversations", value: 1450, w: 14.5 },
    { label: "Closed deals", value: 410, w: 4.1 },
  ];
  return (
    <Section tone="white">
      <div className="grid gap-12 lg:grid-cols-[0.9fr_1.1fr]">
        <SectionHeader
          title="See the whole funnel, not just cost per click"
          lead="OmniConnect records the ad behind every conversation and follows it to the sale. Here is a typical month for a real-estate developer."
        />
        <ul className="space-y-3">
          {stages.map((s, i) => (
            <li key={s.label}>
              <div className="flex justify-between text-sm">
                <span className="font-medium">{s.label}</span>
                <span className="font-semibold tabular-nums">{s.value.toLocaleString("en-IN")}</span>
              </div>
              <div className="mt-1.5 h-9 overflow-hidden rounded-xl bg-paper">
                <div
                  className={cn("h-full origin-left rounded-xl [animation:grow_1.2s_cubic-bezier(.22,1,.36,1)_both]", i === stages.length - 1 ? "bg-volt-500" : "bg-brand-500")}
                  style={{ width: `${Math.max(s.w, 3)}%`, animationDelay: `${i * 0.12}s` }}
                />
              </div>
            </li>
          ))}
        </ul>
      </div>
    </Section>
  );
}

export function InstagramUseCases() {
  const cases = [
    { title: "Giveaways", body: "Comment to enter, follow to qualify, winners messaged automatically." },
    { title: "Product drops", body: "Comment a keyword on the teaser and get the link the moment it goes live." },
    { title: "Lead magnets", body: "Send a guide or discount code by DM in exchange for an email or phone number." },
    { title: "Story replies", body: "Answer poll and question-sticker replies with a tailored follow-up." },
  ];
  return (
    <Section tone="white">
      <SectionHeader title="Four ways brands use Instagram automation" />
      <div className="mt-12 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        {cases.map((c, i) => (
          <Reveal key={c.title} delay={i * 0.06} className="bubble border border-line bg-gradient-to-br from-white to-volt-100/60 p-6">
            <h3 className="text-xl font-semibold">{c.title}</h3>
            <p className="mt-2 text-[0.95rem] leading-relaxed text-muted">{c.body}</p>
          </Reveal>
        ))}
      </div>
    </Section>
  );
}

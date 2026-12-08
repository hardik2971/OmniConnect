import Link from "next/link";
import type { Metadata } from "next";
import { ArrowUpRight } from "lucide-react";
import { buildMetadata, softwareLd } from "@/lib/seo";
import { getSignupUrl } from "@/lib/site";
import { features, getFeature } from "@/content/features";
import { teamSolutions, industrySolutions } from "@/content/solutions";
import { integrations } from "@/content/integrations";
import { plans } from "@/content/plans";
import { homeStats, journey, homeFaqs } from "@/content/home";
import { ButtonLink } from "@/components/ui/button";
import { Container } from "@/components/ui/container";
import { Section, SectionHeader } from "@/components/ui/section";
import { Reveal } from "@/components/ui/reveal";
import { JsonLd } from "@/components/ui/json-ld";
import { DoubleTick } from "@/components/ui/icons";
import { HeroChat } from "@/components/visuals/hero-chat";
import { FlowBuilder } from "@/components/visuals/flow-builder";
import { LogoMarquee } from "@/components/visuals/logo-marquee";
import { StatCounter } from "@/components/visuals/stat-counter";
import { PricingCards } from "@/components/marketing/pricing-cards";
import { Testimonials } from "@/components/marketing/testimonials";
import { Faq } from "@/components/marketing/faq";
import { CtaBand } from "@/components/marketing/cta-band";
import { IntegrationTile } from "@/components/marketing/integration-tile";
import { CheckList } from "@/components/ui/check-list";

export const metadata: Metadata = {
  ...buildMetadata({ path: "/" }),
  title: { absolute: "OmniConnect: WhatsApp Business platform for sales, marketing and support" },
};

const bento = [
  { slug: "team-inbox", span: "lg:col-span-2 lg:row-span-2", feature: true },
  { slug: "campaigns", span: "" },
  { slug: "whatsapp-chatbot", span: "" },
  { slug: "whatsapp-business-calling", span: "" },
  { slug: "click-to-whatsapp-ads", span: "" },
  { slug: "instagram-automation", span: "" },
  { slug: "commerce-payments", span: "" },
  { slug: "whatsapp-business-api", span: "lg:col-span-2" },
  { slug: "automation", span: "" },
];

export default function HomePage() {
  return (
    <>
      <JsonLd data={softwareLd(plans.filter((p) => p.monthly).map((p) => ({ name: p.name, price: p.monthly! })))} />

      {/* Hero */}
      <section className="lagoon grain overflow-hidden pt-32 sm:pt-40">
        <Container className="grid items-center gap-16 pb-20 lg:grid-cols-[1fr_1.08fr] lg:pb-24">
          <div>
            <p className="animate-page-in mb-6 inline-flex items-center gap-2 rounded-full border border-white/15 bg-white/5 py-1 pr-4 pl-1.5 text-sm text-white/80">
              <span className="rounded-full bg-volt-500 px-2 py-0.5 text-xs font-semibold text-white">New</span>
              WhatsApp Business Calling is live
            </p>
            <h1 className="animate-page-in text-[2.75rem] leading-[0.98] font-semibold tracking-[-0.035em] text-white [animation-delay:80ms] sm:text-7xl">
              Sell, support and grow in the chat your customers already open.
            </h1>
            <p className="animate-page-in mt-7 max-w-xl text-lg leading-relaxed text-white/75 [animation-delay:160ms] sm:text-xl">
              OmniConnect brings your WhatsApp number, Instagram DMs and voice calls into one shared inbox, then adds
              campaigns, no-code chatbots, AI and in-chat payments on top.
            </p>
            <div className="animate-page-in mt-9 flex flex-wrap gap-3 [animation-delay:240ms]">
              <ButtonLink href={getSignupUrl({ ref: "home-hero" })} size="lg">
                Start free trial
              </ButtonLink>
              <ButtonLink href="/book-a-demo" variant="outline-light" size="lg">
                Book a demo
              </ButtonLink>
            </div>
            <ul className="animate-page-in mt-8 flex flex-wrap gap-x-6 gap-y-2 text-sm text-white/65 [animation-delay:320ms]">
              {["14-day free trial", "No card required", "Official Meta Business Partner"].map((t) => (
                <li key={t} className="flex items-center gap-2">
                  <DoubleTick className="h-2.5 w-4 text-brand-300" /> {t}
                </li>
              ))}
            </ul>
          </div>
          <div className="animate-page-in [animation-delay:200ms]">
            <HeroChat />
          </div>
        </Container>
        <div className="border-t border-white/10 py-10">
          <LogoMarquee dark />
        </div>
      </section>

      {/* Stats */}
      <section className="bg-white">
        <Container>
          <dl className="grid gap-px overflow-hidden bg-line sm:grid-cols-2 lg:grid-cols-4">
            {homeStats.map((s) => (
              <div key={s.label} className="flex flex-col-reverse justify-end bg-white px-2 py-12 sm:px-8">
                <dt className="mt-3 max-w-[16rem] text-muted">{s.label}</dt>
                <dd>
                  <StatCounter value={s.value} suffix={s.suffix} className="font-display text-5xl font-semibold tracking-tight sm:text-6xl" />
                </dd>
              </div>
            ))}
          </dl>
        </Container>
      </section>

      {/* Journey */}
      <Section>
        <SectionHeader
          title="One platform for the whole conversation"
          lead="From the first ad click to the fifth repeat order, every step happens in the same thread, with the same customer record."
        />
        <ol className="relative mt-16 grid gap-6 md:grid-cols-2 lg:grid-cols-4">
          <span aria-hidden className="absolute top-6 right-8 left-8 hidden h-px bg-gradient-to-r from-brand-300 via-volt-400 to-brand-300 lg:block" />
          {journey.map((j, i) => {
            const f = getFeature(j.feature)!;
            return (
              <Reveal as="li" key={j.title} delay={i * 0.1} className="relative">
                <span className="relative z-10 flex size-12 items-center justify-center rounded-full bg-lagoon-900 font-display text-lg font-semibold text-white ring-8 ring-paper">
                  {i + 1}
                </span>
                <h3 className="mt-6 text-2xl font-semibold">{j.title}</h3>
                <p className="mt-2 leading-relaxed text-muted">{j.body}</p>
                <Link href={`/features/${f.slug}`} className="mt-4 inline-flex min-h-10 items-center gap-1 text-sm font-semibold text-brand-600 hover:underline">
                  {f.name} <ArrowUpRight className="size-4" aria-hidden />
                </Link>
              </Reveal>
            );
          })}
        </ol>
      </Section>

      {/* Flow builder */}
      <Section tone="white">
        <div className="grid items-center gap-14 lg:grid-cols-[0.8fr_1.2fr]">
          <div>
            <SectionHeader
              kicker="No-code chatbots"
              title="Draw the conversation. OmniConnect runs it."
              lead="Drag blocks onto a canvas, connect them with conditions and API calls, and publish. Hand off to a person or the AI agent at any step."
            />
            <CheckList className="mt-8" items={["30+ templates for leads, bookings and orders", "Native WhatsApp Flows forms", "Drop-off analytics on every block"]} />
            <ButtonLink href="/features/no-code-chatbots" variant="outline" className="mt-9">
              Explore the flow builder
            </ButtonLink>
          </div>
          <Reveal>
            <FlowBuilder className="shadow-[0_40px_100px_-50px_rgb(5_43_38/0.6)]" />
          </Reveal>
        </div>
      </Section>

      {/* Feature bento */}
      <Section>
        <div className="flex flex-wrap items-end justify-between gap-6">
          <SectionHeader title="Everything a conversation needs, in one place" />
          <ButtonLink href="/features" variant="outline">
            See all features
          </ButtonLink>
        </div>
        <div className="mt-12 grid gap-4 sm:grid-cols-2 lg:grid-cols-4 lg:auto-rows-[minmax(13rem,auto)]">
          {bento.map((b, i) => {
            const f = features.find((x) => x.slug === b.slug)!;
            return (
              <Reveal key={f.slug} delay={(i % 4) * 0.05} className={b.span}>
                <Link
                  href={`/features/${f.slug}`}
                  className={
                    b.feature
                      ? "lagoon grain bubble group flex h-full flex-col justify-between p-8"
                      : "group bubble flex h-full flex-col border border-line bg-white p-6 transition-[border-color,box-shadow] hover:border-brand-300 hover:shadow-[0_20px_50px_-30px_rgb(5_43_38/0.5)]"
                  }
                >
                  <span className={b.feature ? "flex size-12 items-center justify-center rounded-2xl bg-white/10 text-brand-300" : "flex size-10 items-center justify-center rounded-xl bg-brand-50 text-brand-600"}>
                    <f.icon className={b.feature ? "size-6" : "size-5"} aria-hidden />
                  </span>
                  <div className={b.feature ? "mt-16" : "mt-auto pt-8"}>
                    <h3 className={b.feature ? "text-3xl font-semibold sm:text-4xl" : "text-xl font-semibold"}>{f.name}</h3>
                    <p className={b.feature ? "mt-3 max-w-md text-lg text-white/75" : "mt-2 text-[0.95rem] leading-relaxed text-muted"}>{f.blurb}</p>
                    {b.feature && <p className="mt-6 text-sm font-semibold text-brand-300 underline-offset-4 group-hover:underline">Tour the inbox</p>}
                  </div>
                </Link>
              </Reveal>
            );
          })}
        </div>
      </Section>

      {/* Solutions */}
      <Section tone="white">
        <SectionHeader title="Built for the teams that talk to customers" lead="Marketing, sales and support share one inbox and one customer record, so handoffs stop losing context." />
        <div className="mt-12 grid gap-5 md:grid-cols-3">
          {teamSolutions.map((s, i) => (
            <Reveal key={s.slug} delay={i * 0.08}>
              <Link href={`/solutions/${s.slug}`} className="group bubble flex h-full flex-col bg-paper p-7 transition-colors hover:bg-brand-50">
                <s.icon className="size-6 text-brand-600" aria-hidden />
                <h3 className="mt-6 text-2xl font-semibold">For {s.name.toLowerCase()}</h3>
                <p className="mt-2 flex-1 leading-relaxed text-muted">{s.blurb}</p>
                <p className="mt-6 font-display text-4xl font-semibold">
                  {s.outcomes[0].value}
                  {s.outcomes[0].suffix}
                </p>
                <p className="text-sm text-muted">{s.outcomes[0].label}</p>
              </Link>
            </Reveal>
          ))}
        </div>
        <div className="mt-10 flex flex-wrap items-center gap-2">
          <span className="mr-2 text-sm font-semibold text-muted">Also built for</span>
          {industrySolutions.map((s) => (
            <Link key={s.slug} href={`/solutions/${s.slug}`} className="inline-flex items-center gap-2 rounded-full border border-line px-4 py-2 text-sm font-medium transition-colors hover:border-brand-300 hover:bg-brand-50">
              <s.icon className="size-4 text-brand-600" aria-hidden /> {s.name}
            </Link>
          ))}
        </div>
      </Section>

      {/* Testimonials */}
      <Section>
        <SectionHeader title="Teams that moved their customers to WhatsApp" />
        <div className="mt-12">
          <Testimonials />
        </div>
        <Link href="/resources/customers" className="mt-8 inline-flex min-h-10 items-center font-semibold text-brand-600 underline-offset-4 hover:underline">
          Read customer stories
        </Link>
      </Section>

      {/* Pricing */}
      <Section id="pricing" tone="white">
        <SectionHeader align="center" title="Simple plans that grow with you" lead="Start free for 14 days. Meta's messaging charges are passed through at cost." />
        <div className="mt-12">
          <PricingCards refName="home-pricing" />
        </div>
        <p className="mt-10 text-center">
          <Link href="/pricing#compare" className="inline-flex min-h-10 items-center font-semibold text-brand-600 underline-offset-4 hover:underline">
            Compare every feature by plan
          </Link>
        </p>
      </Section>

      {/* Integrations */}
      <Section tone="mint">
        <div className="flex flex-wrap items-end justify-between gap-6">
          <SectionHeader title="Connects to the tools you already run on" lead="Shopify, HubSpot, Google Sheets, Razorpay and more, plus a REST API and webhooks for everything else." />
          <ButtonLink href="/integrations" variant="outline">
            Browse integrations
          </ButtonLink>
        </div>
        <div className="mt-12 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
          {integrations
            .filter((i) => i.popular)
            .map((i) => (
              <IntegrationTile key={i.slug} integration={i} />
            ))}
        </div>
      </Section>

      {/* FAQ */}
      <Section tone="white">
        <div className="grid gap-12 lg:grid-cols-[1fr_1.6fr]">
          <SectionHeader title="Questions teams ask before switching" lead={<>More in our <Link href="/pricing#faq" className="font-semibold text-brand-600 underline underline-offset-4">pricing FAQ</Link>.</>} />
          <Faq items={homeFaqs} />
        </div>
      </Section>

      <CtaBand refName="home-cta" />
    </>
  );
}

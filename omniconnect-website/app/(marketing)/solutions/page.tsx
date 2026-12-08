import Link from "next/link";
import type { Metadata } from "next";
import { buildMetadata } from "@/lib/seo";
import { getSignupUrl } from "@/lib/site";
import { teamSolutions, industrySolutions } from "@/content/solutions";
import { PageHero } from "@/components/marketing/page-hero";
import { CtaBand } from "@/components/marketing/cta-band";
import { ButtonLink } from "@/components/ui/button";
import { Section, SectionHeader } from "@/components/ui/section";
import { Reveal } from "@/components/ui/reveal";

export const metadata: Metadata = buildMetadata({
  title: "Solutions by team and industry",
  description:
    "See how marketing, sales and support teams, and businesses in e-commerce, education, healthcare, real estate, finance and travel, use OmniConnect on WhatsApp.",
  path: "/solutions",
});

export default function SolutionsPage() {
  return (
    <>
      <PageHero
        crumbs={[{ name: "Solutions", path: "/solutions" }]}
        title="Whatever you sell, your customers are already on WhatsApp"
        subtitle="Pick your team or your industry to see the plays that work, the results to expect and the features behind them."
        actions={
          <>
            <ButtonLink href={getSignupUrl({ ref: "solutions" })} size="lg">
              Start free trial
            </ButtonLink>
            <ButtonLink href="/roi-calculator" variant="outline-light" size="lg">
              Estimate your ROI
            </ButtonLink>
          </>
        }
      />
      <Section>
        <SectionHeader title="By team" />
        <div className="mt-12 grid gap-5 md:grid-cols-3">
          {teamSolutions.map((s, i) => (
            <Reveal key={s.slug} delay={i * 0.08}>
              <Link href={`/solutions/${s.slug}`} className={i === 0 ? "lagoon grain bubble group flex h-full flex-col p-8" : "group bubble flex h-full flex-col border border-line bg-white p-8 transition-colors hover:border-brand-300"}>
                <s.icon className={i === 0 ? "size-7 text-brand-300" : "size-7 text-brand-600"} aria-hidden />
                <h2 className="mt-8 text-3xl font-semibold">{s.name}</h2>
                <p className={i === 0 ? "mt-2 flex-1 text-white/75" : "mt-2 flex-1 text-muted"}>{s.blurb}</p>
                <ul className="mt-8 space-y-1 text-sm">
                  {s.outcomes.map((o) => (
                    <li key={o.label}>
                      <span className="font-semibold">
                        {o.value}
                        {o.suffix}
                      </span>{" "}
                      <span className={i === 0 ? "text-white/65" : "text-muted"}>{o.label}</span>
                    </li>
                  ))}
                </ul>
              </Link>
            </Reveal>
          ))}
        </div>
      </Section>
      <Section tone="white">
        <SectionHeader title="By industry" />
        <div className="mt-12 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
          {industrySolutions.map((s, i) => (
            <Reveal key={s.slug} delay={(i % 3) * 0.06}>
              <Link href={`/solutions/${s.slug}`} className="group bubble flex h-full gap-5 border border-line bg-paper p-6 transition-colors hover:border-brand-300 hover:bg-brand-50">
                <span className="flex size-12 shrink-0 items-center justify-center rounded-2xl bg-white text-brand-600">
                  <s.icon className="size-6" aria-hidden />
                </span>
                <span>
                  <span className="block text-xl font-semibold">{s.name}</span>
                  <span className="mt-1 block text-[0.95rem] text-muted">{s.blurb}</span>
                </span>
              </Link>
            </Reveal>
          ))}
        </div>
      </Section>
      <CtaBand refName="solutions-cta" />
    </>
  );
}

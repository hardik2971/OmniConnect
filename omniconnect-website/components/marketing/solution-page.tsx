import Link from "next/link";
import type { ReactNode } from "react";
import { getFeature } from "@/content/features";
import type { Solution } from "@/content/solutions";
import { getSignupUrl } from "@/lib/site";
import { ButtonLink } from "@/components/ui/button";
import { Section, SectionHeader } from "@/components/ui/section";
import { Reveal } from "@/components/ui/reveal";
import { PageHero } from "./page-hero";
import { CtaBand } from "./cta-band";
import { Faq } from "./faq";

/** Shared template for team and industry solution pages. */
export function SolutionPage({ solution, visual, children }: { solution: Solution; visual?: ReactNode; children?: ReactNode }) {
  return (
    <>
      <PageHero
        crumbs={[
          { name: "Solutions", path: "/solutions" },
          { name: solution.name, path: `/solutions/${solution.slug}` },
        ]}
        kicker={solution.kind === "team" ? `OmniConnect for ${solution.name.toLowerCase()} teams` : `OmniConnect for ${solution.name.toLowerCase()}`}
        title={solution.title}
        subtitle={solution.subtitle}
        actions={
          <>
            <ButtonLink href={getSignupUrl({ ref: `solution-${solution.slug}` })} size="lg">
              Start free trial
            </ButtonLink>
            <ButtonLink href="/book-a-demo" variant="outline-light" size="lg">
              Book a demo
            </ButtonLink>
          </>
        }
        visual={visual}
      >
        <dl className="mt-12 grid max-w-xl grid-cols-3 gap-6 border-t border-white/15 pt-8">
          {solution.outcomes.map((o) => (
            <div key={o.label}>
              <dt className="font-display text-lg leading-tight font-semibold text-white sm:text-xl">{o.value}</dt>
              <dd className="mt-1 text-sm text-white/65">{o.label}</dd>
            </div>
          ))}
        </dl>
      </PageHero>

      <Section>
        <div className="grid gap-12 lg:grid-cols-[1fr_1.3fr]">
          <SectionHeader title="Sound familiar?" lead="The problems we hear most often before teams move to OmniConnect." />
          <ul className="space-y-3">
            {solution.pains.map((p, i) => (
              <Reveal as="li" key={p} delay={i * 0.08} className="bubble border border-line bg-white px-6 py-5 text-lg leading-snug">
                {p}
              </Reveal>
            ))}
          </ul>
        </div>
      </Section>

      <Section tone="white">
        <SectionHeader title="The plays teams run on OmniConnect" />
        <div className="mt-12 grid gap-5 md:grid-cols-2">
          {solution.plays.map((play, i) => {
            const f = getFeature(play.feature);
            return (
              <Reveal key={play.title} delay={(i % 2) * 0.08}>
                <Link
                  href={`/features/${play.feature}`}
                  className="group bubble flex h-full flex-col border border-line bg-paper p-7 transition-[border-color,background-color] hover:border-brand-300 hover:bg-brand-50"
                >
                  {f && (
                    <span className="flex items-center gap-2 text-sm font-semibold text-brand-600">
                      <f.icon className="size-4" aria-hidden /> {f.name}
                    </span>
                  )}
                  <h3 className="mt-4 text-2xl font-semibold">{play.title}</h3>
                  <p className="mt-2 flex-1 leading-relaxed text-muted">{play.body}</p>
                  <span className="mt-5 text-sm font-semibold text-ink underline-offset-4 group-hover:underline">See how it works</span>
                </Link>
              </Reveal>
            );
          })}
        </div>
      </Section>

      {children}

      <Section tone="mint">
        <div className="grid gap-12 lg:grid-cols-[1fr_1.6fr]">
          <SectionHeader title="Common questions" />
          <Faq items={solution.faqs} />
        </div>
      </Section>

      <CtaBand refName={`solution-${solution.slug}-cta`} />
    </>
  );
}

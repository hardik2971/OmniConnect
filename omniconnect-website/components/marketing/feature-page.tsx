import Link from "next/link";
import { PlugZap } from "lucide-react";
import type { ReactNode } from "react";
import { getFeature, type FeatureDetail } from "@/content/features";
import { getSignupUrl } from "@/lib/site";
import { ButtonLink } from "@/components/ui/button";
import { Section, SectionHeader } from "@/components/ui/section";
import { Reveal } from "@/components/ui/reveal";
import { CheckList } from "@/components/ui/check-list";
import { JsonLd } from "@/components/ui/json-ld";
import { PageHero } from "./page-hero";
import { CtaBand } from "./cta-band";
import { Faq } from "./faq";
import { FeatureVisualView } from "@/components/visuals/feature-visuals";
import { site } from "@/lib/site";

/** Shared template for every feature page; dedicated routes can append bespoke sections via `children`. */
export function FeaturePage({ feature, children }: { feature: FeatureDetail; children?: ReactNode }) {
  const related = feature.related.map(getFeature).filter((f): f is FeatureDetail => Boolean(f));
  return (
    <>
      <JsonLd
        data={{
          "@context": "https://schema.org",
          "@type": "SoftwareApplication",
          name: `${site.name} ${feature.name}`,
          applicationCategory: "BusinessApplication",
          operatingSystem: "Web",
          description: feature.metaDescription,
          featureList: feature.highlights.map((h) => h.title),
          url: `${site.url}/features/${feature.slug}`,
        }}
      />
      <PageHero
        crumbs={[
          { name: "Features", path: "/features" },
          { name: feature.name, path: `/features/${feature.slug}` },
        ]}
        kicker={feature.name}
        title={feature.title}
        subtitle={feature.subtitle}
        actions={
          <>
            <ButtonLink href={getSignupUrl({ ref: `feature-${feature.slug}` })} size="lg">
              Start free trial
            </ButtonLink>
            <ButtonLink href="/book-a-demo" variant="outline-light" size="lg">
              Book a demo
            </ButtonLink>
          </>
        }
        visual={<FeatureVisualView visual={feature.visual} />}
      />

      <section className="border-b border-line bg-white">
        <dl className="mx-auto grid max-w-7xl gap-px bg-line sm:grid-cols-3">
          {feature.stats.map((s) => (
            <div key={s.label} className="bg-white px-8 py-10">
              <dt className="font-display text-3xl font-semibold tracking-tight text-ink">{s.value}</dt>
              <dd className="mt-2 text-muted">{s.label}</dd>
            </div>
          ))}
        </dl>
      </section>

      <Section>
        <SectionHeader title={`What ${feature.name} does for your team`} lead={feature.blurb} />
        <div className={`mt-14 grid gap-5 sm:grid-cols-2 ${feature.highlights.length % 3 === 0 ? "lg:grid-cols-3" : "lg:grid-cols-4"}`}>
          {feature.highlights.map((h, i) => (
            <Reveal key={h.title} delay={(i % 3) * 0.06} className="bubble border border-line bg-white p-7">
              <span className="flex size-11 items-center justify-center rounded-2xl bg-brand-50 text-brand-600">
                <h.icon className="size-5" aria-hidden />
              </span>
              <h3 className="mt-5 text-xl font-semibold">{h.title}</h3>
              <p className="mt-2 leading-relaxed text-muted">{h.body}</p>
            </Reveal>
          ))}
        </div>
        {feature.requires && (
          <aside className="mt-10 flex max-w-4xl gap-4 rounded-3xl border border-dashed border-brand-300 bg-brand-50 p-6">
            <span className="flex size-10 shrink-0 items-center justify-center rounded-xl bg-white text-brand-600">
              <PlugZap className="size-5" aria-hidden />
            </span>
            <div>
              <h3 className="font-semibold">What you need</h3>
              <p className="mt-1 leading-relaxed text-muted">{feature.requires}</p>
            </div>
          </aside>
        )}
      </Section>

      <Section tone="lagoon">
        <div className="grid gap-14 lg:grid-cols-[1fr_1.1fr]">
          <div>
            <SectionHeader dark title="Live in three steps" lead="Most teams go from signup to their first live conversation the same day." />
            <ol className="mt-10 space-y-4">
              {feature.steps.map((s, i) => (
                <Reveal as="li" key={s.title} delay={i * 0.1} className="glass flex gap-5 rounded-3xl p-6">
                  <span className="font-display text-3xl font-semibold text-brand-300 tabular-nums">{i + 1}</span>
                  <div>
                    <h3 className="text-lg font-semibold">{s.title}</h3>
                    <p className="mt-1 text-white/70">{s.body}</p>
                  </div>
                </Reveal>
              ))}
            </ol>
          </div>
          <div className="lg:pt-4">
            <h3 className="font-display text-2xl font-semibold">Also included</h3>
            <CheckList dark items={feature.benefits} className="mt-6 text-lg" />
            {related.length > 0 && (
              <div className="mt-12">
                <p className="text-sm font-semibold text-white/60">Works well with</p>
                <ul className="mt-4 grid gap-3 sm:grid-cols-3 lg:grid-cols-1 xl:grid-cols-3">
                  {related.map((r) => (
                    <li key={r.slug}>
                      <Link href={`/features/${r.slug}`} className="glass flex h-full items-center gap-3 rounded-2xl p-4 transition-colors hover:bg-white/15">
                        <r.icon className="size-5 shrink-0 text-brand-300" aria-hidden />
                        <span className="font-semibold">{r.name}</span>
                      </Link>
                    </li>
                  ))}
                </ul>
              </div>
            )}
          </div>
        </div>
      </Section>

      {children}

      <Section tone="white">
        <div className="grid gap-12 lg:grid-cols-[1fr_1.6fr]">
          <SectionHeader title="Questions, answered" lead={<>Something else on your mind? <Link className="font-semibold text-brand-600 underline underline-offset-4" href="/contact-sales">Ask our team</Link>.</>} />
          <Faq items={feature.faqs} />
        </div>
      </Section>

      <CtaBand refName={`feature-${feature.slug}-cta`} />
    </>
  );
}

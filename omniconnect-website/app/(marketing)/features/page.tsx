import Link from "next/link";
import type { Metadata } from "next";
import { buildMetadata } from "@/lib/seo";
import { getSignupUrl, site } from "@/lib/site";
import { features, featureGroups, alsoIncluded, getFeature, type FeatureDetail } from "@/content/features";
import { PageHero } from "@/components/marketing/page-hero";
import { CtaBand } from "@/components/marketing/cta-band";
import { ButtonLink } from "@/components/ui/button";
import { Container } from "@/components/ui/container";
import { Section, SectionHeader } from "@/components/ui/section";
import { Reveal } from "@/components/ui/reveal";
import { JsonLd } from "@/components/ui/json-ld";
import { DoubleTick } from "@/components/ui/icons";
import { OmnichannelVisual } from "@/components/visuals/more-visuals";

export const metadata: Metadata = buildMetadata({
  title: "Features",
  description:
    "Every OmniConnect feature: omnichannel inbox, WhatsApp and phone calls, AI agent and Copilot, no-code chatbots, campaigns on any channel, email, Meta ads, comment to DM, commerce, CRM, bookings, analytics and security.",
  path: "/features",
});

function FeatureCard({ f }: { f: FeatureDetail }) {
  return (
    <Link
      href={`/features/${f.slug}`}
      className="group bubble flex h-full flex-col border border-line bg-white p-7 transition-[border-color,box-shadow] hover:border-brand-300 hover:shadow-[0_20px_50px_-30px_rgb(5_43_38/0.5)]"
    >
      <span className="flex size-11 items-center justify-center rounded-2xl bg-brand-50 text-brand-600 transition-colors group-hover:bg-brand-500 group-hover:text-white">
        <f.icon className="size-5" aria-hidden />
      </span>
      <h3 className="mt-6 text-2xl font-semibold">{f.name}</h3>
      <p className="mt-2 leading-relaxed text-muted">{f.blurb}</p>
      <ul className="mt-5 flex-1 space-y-1.5 border-t border-line pt-4 text-[0.95rem]">
        {f.highlights.slice(0, 3).map((h) => (
          <li key={h.title} className="flex gap-2">
            <DoubleTick className="mt-1.5 h-2.5 w-4 shrink-0 text-brand-500" />
            <span className="text-ink/80">{h.title}</span>
          </li>
        ))}
      </ul>
      <span className="mt-6 text-sm font-semibold text-brand-600 underline-offset-4 group-hover:underline">Learn more</span>
    </Link>
  );
}

export default function FeaturesPage() {
  return (
    <>
      <JsonLd
        data={{
          "@context": "https://schema.org",
          "@type": "ItemList",
          name: `${site.name} features`,
          itemListElement: features.map((f, i) => ({
            "@type": "ListItem",
            position: i + 1,
            name: f.name,
            url: `${site.url}/features/${f.slug}`,
          })),
        }}
      />
      <PageHero
        crumbs={[{ name: "Features", path: "/features" }]}
        title="Everything your team needs to talk, sell and support on every channel"
        subtitle="WhatsApp first, with Instagram, Messenger, Telegram, SMS, email, website chat and phone lines beside it. One inbox, one customer record, and AI that helps at every step."
        actions={
          <>
            <ButtonLink href={getSignupUrl({ ref: "features" })} size="lg">
              Start free trial
            </ButtonLink>
            <ButtonLink href="/book-a-demo" variant="outline-light" size="lg">
              Book a demo
            </ButtonLink>
          </>
        }
        visual={<OmnichannelVisual />}
      />

      <nav aria-label="Feature groups" className="sticky top-[4.5rem] z-30 border-b border-line bg-white/90 backdrop-blur-xl">
        <Container>
          <ul className="-mx-2 flex gap-1 overflow-x-auto py-3 [scrollbar-width:none]">
            {featureGroups.map((g) => (
              <li key={g.id} className="shrink-0">
                <a href={`#${g.id}`} className="inline-flex min-h-10 items-center rounded-full px-4 text-sm font-semibold text-ink/75 transition-colors hover:bg-brand-50 hover:text-brand-600">
                  {g.title}
                </a>
              </li>
            ))}
            <li className="shrink-0">
              <a href="#also-included" className="inline-flex min-h-10 items-center rounded-full px-4 text-sm font-semibold text-ink/75 transition-colors hover:bg-brand-50 hover:text-brand-600">
                Also included
              </a>
            </li>
          </ul>
        </Container>
      </nav>

      {featureGroups.map((g, gi) => (
        <Section key={g.id} id={g.id} tone={gi % 2 ? "white" : "paper"} className="scroll-mt-32">
          <SectionHeader title={g.title} lead={g.lead} />
          <div className={`mt-12 grid gap-5 sm:grid-cols-2 ${g.slugs.length === 4 ? "xl:grid-cols-4" : "lg:grid-cols-3"}`}>
            {g.slugs.map((slug, i) => (
              <Reveal key={slug} delay={(i % 3) * 0.06}>
                <FeatureCard f={getFeature(slug)!} />
              </Reveal>
            ))}
          </div>
        </Section>
      ))}

      <Section id="also-included" tone="mint" className="scroll-mt-32">
        <div className="grid gap-12 lg:grid-cols-[1fr_1.6fr]">
          <SectionHeader
            title="Also included"
            lead="Smaller things that make daily work easier. They come with the Pro plan, like everything else on this page."
          />
          <ul className="flex flex-wrap content-start gap-2.5">
            {alsoIncluded.map((item) => (
              <li key={item} className="inline-flex items-center gap-2 rounded-full border border-brand-100 bg-white px-4 py-2 text-[0.95rem]">
                <DoubleTick className="h-2.5 w-4 shrink-0 text-brand-500" />
                {item}
              </li>
            ))}
          </ul>
        </div>
      </Section>

      <CtaBand refName="features-cta" />
    </>
  );
}

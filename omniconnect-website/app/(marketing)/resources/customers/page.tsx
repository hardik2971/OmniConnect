import type { Metadata } from "next";
import { buildMetadata } from "@/lib/seo";
import { industryUseCases } from "@/content/resources";
import { PageHero } from "@/components/marketing/page-hero";
import { UseCases } from "@/components/marketing/use-cases";
import { CtaBand } from "@/components/marketing/cta-band";
import { Monogram } from "@/components/marketing/integration-tile";
import { Section, SectionHeader } from "@/components/ui/section";
import { Reveal } from "@/components/ui/reveal";
import { LogoMarquee } from "@/components/visuals/logo-marquee";

export const metadata: Metadata = buildMetadata({
  title: "Use cases",
  description: "How D2C brands, real-estate teams, clinics, schools and hotels can sell and support customers on WhatsApp with OmniConnect.",
  path: "/resources/customers",
});

export default function CustomersPage() {
  return (
    <>
      <PageHero
        compact
        crumbs={[{ name: "Use cases", path: "/resources/customers" }]}
        title="How teams use OmniConnect on WhatsApp"
        subtitle="Common plays by industry, and the parts of OmniConnect each one is built with."
      />
      <Section>
        <div className="grid gap-5 md:grid-cols-2 lg:grid-cols-3">
          {industryUseCases.map((c, i) => (
            <Reveal key={c.industry} delay={(i % 3) * 0.06}>
              <article className="bubble flex h-full flex-col border border-line bg-white p-7">
                <div className="flex items-center gap-3">
                  <Monogram name={c.industry} color={c.color} className="uppercase" />
                  <h2 className="text-lg font-semibold">{c.industry}</h2>
                </div>
                <h3 className="mt-6 text-2xl leading-tight font-semibold">{c.headline}</h3>
                <p className="mt-3 flex-1 leading-relaxed text-muted">{c.summary}</p>
                <div className="mt-6">
                  <p className="text-sm text-muted">Built with</p>
                  <ul className="mt-2 flex flex-wrap gap-2">
                    {c.builtWith.map((b) => (
                      <li key={b} className="rounded-full bg-brand-50 px-3 py-1 text-sm font-medium text-brand-600">
                        {b}
                      </li>
                    ))}
                  </ul>
                </div>
              </article>
            </Reveal>
          ))}
        </div>
      </Section>
      <Section tone="white">
        <SectionHeader title="By team" />
        <div className="mt-12">
          <UseCases />
        </div>
      </Section>
      <section className="bg-paper py-14">
        <LogoMarquee label="Connects to the tools you already use" />
      </section>
      <CtaBand refName="customers-cta" title="Put these plays to work for your team." />
    </>
  );
}

import type { Metadata } from "next";
import { buildMetadata } from "@/lib/seo";
import { customerStories } from "@/content/resources";
import { PageHero } from "@/components/marketing/page-hero";
import { Testimonials } from "@/components/marketing/testimonials";
import { CtaBand } from "@/components/marketing/cta-band";
import { Monogram } from "@/components/marketing/integration-tile";
import { Section, SectionHeader } from "@/components/ui/section";
import { Reveal } from "@/components/ui/reveal";
import { LogoMarquee } from "@/components/visuals/logo-marquee";

export const metadata: Metadata = buildMetadata({
  title: "Customer stories",
  description: "How D2C brands, real-estate developers, clinics, schools and hotels grow and support customers on WhatsApp with OmniConnect.",
  path: "/resources/customers",
});

export default function CustomersPage() {
  return (
    <>
      <PageHero
        compact
        crumbs={[{ name: "Customer stories", path: "/resources/customers" }]}
        title="Results from teams who moved their customers to WhatsApp"
        subtitle="Real numbers from businesses running sales, marketing and support on OmniConnect."
      />
      <Section>
        <div className="grid gap-5 md:grid-cols-2 lg:grid-cols-3">
          {customerStories.map((c, i) => (
            <Reveal key={c.company} delay={(i % 3) * 0.06}>
              <article className="bubble flex h-full flex-col border border-line bg-white p-7">
                <div className="flex items-center gap-3">
                  <Monogram name={c.company} color={c.color} />
                  <div>
                    <h2 className="text-lg font-semibold">{c.company}</h2>
                    <p className="text-sm text-muted">{c.industry}</p>
                  </div>
                </div>
                <h3 className="mt-6 text-2xl leading-tight font-semibold">{c.headline}</h3>
                <p className="mt-3 leading-relaxed text-muted">{c.summary}</p>
                <dl className="mt-6 grid grid-cols-2 gap-3">
                  {c.metrics.map((m) => (
                    <div key={m.label} className="flex flex-col-reverse rounded-2xl bg-brand-50 p-4">
                      <dt className="text-sm text-muted">{m.label}</dt>
                      <dd className="font-display text-2xl font-semibold">{m.value}</dd>
                    </div>
                  ))}
                </dl>
                <blockquote className="mt-6 border-l-2 border-volt-500 pl-4 text-ink/85">
                  &ldquo;{c.quote}&rdquo;
                  <footer className="mt-2 text-sm text-muted">
                    {c.person}, {c.role}
                  </footer>
                </blockquote>
              </article>
            </Reveal>
          ))}
        </div>
      </Section>
      <Section tone="white">
        <SectionHeader title="In their words" />
        <div className="mt-12">
          <Testimonials />
        </div>
      </Section>
      <section className="bg-paper py-14">
        <LogoMarquee label="Their WhatsApp connects to" />
      </section>
      <CtaBand refName="customers-cta" title="Write the next story with us." />
    </>
  );
}

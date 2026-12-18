import type { Metadata } from "next";
import { buildMetadata } from "@/lib/seo";
import { companyValues, productPillars } from "@/content/resources";
import { homeStats } from "@/content/home";
import { PageHero } from "@/components/marketing/page-hero";
import { CtaBand } from "@/components/marketing/cta-band";
import { ButtonLink } from "@/components/ui/button";
import { Section, SectionHeader } from "@/components/ui/section";
import { Reveal } from "@/components/ui/reveal";

export const metadata: Metadata = buildMetadata({
  title: "About us",
  description: "OmniConnect is the WhatsApp-first omnichannel platform for teams who sell and support in conversation. Learn what we believe and what the platform is built around.",
  path: "/about",
});

export default function AboutPage() {
  return (
    <>
      <PageHero
        crumbs={[{ name: "About", path: "/about" }]}
        title="We think the best customer experience is a good conversation"
        subtitle="OmniConnect is built around one idea: your whole team should be able to answer, sell and support on WhatsApp and every other channel customers use, from one place, without passing a phone around."
        actions={
          <>
            <ButtonLink href="/book-a-demo" size="lg">
              Book a demo
            </ButtonLink>
            <ButtonLink href="/contact-sales" variant="outline-light" size="lg">
              Get in touch
            </ButtonLink>
          </>
        }
      />
      <section className="bg-white">
        <dl className="mx-auto grid max-w-7xl gap-px bg-line sm:grid-cols-2 lg:grid-cols-4">
          {homeStats.map((s) => (
            <div key={s.label} className="bg-white px-8 py-10">
              <dt className="font-display text-3xl font-semibold">{s.value}</dt>
              <dd className="mt-2 text-muted">{s.label}</dd>
            </div>
          ))}
        </dl>
      </section>
      <Section>
        <SectionHeader title="What we believe" />
        <div className="mt-12 grid gap-5 md:grid-cols-3">
          {companyValues.map((v, i) => (
            <Reveal key={v.title} delay={i * 0.08} className="bubble border border-line bg-white p-8">
              <h3 className="text-2xl font-semibold">{v.title}</h3>
              <p className="mt-3 leading-relaxed text-muted">{v.body}</p>
            </Reveal>
          ))}
        </div>
      </Section>
      <Section tone="white">
        <SectionHeader title="What OmniConnect is built around" />
        <ol className="relative mt-12 space-y-10 border-l border-line pl-8 sm:pl-12">
          {productPillars.map((m, i) => (
            <Reveal as="li" key={m.label} delay={i * 0.08} className="relative">
              <span className="absolute top-1.5 -left-[2.4rem] size-3.5 rounded-full bg-brand-500 ring-4 ring-white sm:-left-[3.4rem]" aria-hidden />
              <p className="font-display text-3xl font-semibold text-brand-600">{m.label}</p>
              <p className="mt-1 max-w-2xl text-lg">{m.text}</p>
            </Reveal>
          ))}
        </ol>
      </Section>
      <CtaBand refName="about-cta" />
    </>
  );
}

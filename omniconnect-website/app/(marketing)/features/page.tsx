import Link from "next/link";
import type { Metadata } from "next";
import { buildMetadata } from "@/lib/seo";
import { getSignupUrl } from "@/lib/site";
import { features } from "@/content/features";
import { PageHero } from "@/components/marketing/page-hero";
import { CtaBand } from "@/components/marketing/cta-band";
import { ButtonLink } from "@/components/ui/button";
import { Section, SectionHeader } from "@/components/ui/section";
import { Reveal } from "@/components/ui/reveal";
import { FlowBuilder } from "@/components/visuals/flow-builder";

export const metadata: Metadata = buildMetadata({
  title: "Features",
  description:
    "Explore OmniConnect features: shared team inbox, WhatsApp campaigns, AI chatbot, no-code flow builder, WhatsApp calling, Click-to-WhatsApp ads, Instagram automation, payments and the WhatsApp Business API.",
  path: "/features",
});

const groups = [
  { title: "Talk to customers", lead: "One inbox for every chat and call.", slugs: ["team-inbox", "whatsapp-business-calling", "instagram-automation"] },
  { title: "Grow and automate", lead: "Reach the right people and let software handle the repetition.", slugs: ["campaigns", "click-to-whatsapp-ads", "no-code-chatbots", "whatsapp-chatbot", "automation"] },
  { title: "Sell and measure", lead: "Take payment in the chat and see what every conversation earns.", slugs: ["commerce-payments", "analytics", "whatsapp-business-api"] },
];

export default function FeaturesPage() {
  return (
    <>
      <PageHero
        crumbs={[{ name: "Features", path: "/features" }]}
        title="Every tool your team needs to work on WhatsApp"
        subtitle="Inbox, campaigns, chatbots, calling, ads, Instagram and payments, built on the official WhatsApp Business API and sharing one customer record."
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
        visual={<FlowBuilder />}
      />
      {groups.map((g, gi) => (
        <Section key={g.title} tone={gi % 2 ? "white" : "paper"}>
          <SectionHeader title={g.title} lead={g.lead} />
          <div className="mt-12 grid gap-5 sm:grid-cols-2 lg:grid-cols-3">
            {g.slugs.map((slug, i) => {
              const f = features.find((x) => x.slug === slug)!;
              return (
                <Reveal key={slug} delay={(i % 3) * 0.06}>
                  <Link
                    href={`/features/${f.slug}`}
                    className="group bubble flex h-full flex-col border border-line bg-white p-7 transition-[border-color,box-shadow] hover:border-brand-300 hover:shadow-[0_20px_50px_-30px_rgb(5_43_38/0.5)]"
                  >
                    <span className="flex size-11 items-center justify-center rounded-2xl bg-brand-50 text-brand-600 transition-colors group-hover:bg-brand-500 group-hover:text-white">
                      <f.icon className="size-5" aria-hidden />
                    </span>
                    <h3 className="mt-6 text-2xl font-semibold">{f.name}</h3>
                    <p className="mt-2 flex-1 leading-relaxed text-muted">{f.blurb}</p>
                    <span className="mt-6 text-sm font-semibold text-brand-600 underline-offset-4 group-hover:underline">Learn more</span>
                  </Link>
                </Reveal>
              );
            })}
          </div>
        </Section>
      ))}
      <CtaBand refName="features-cta" />
    </>
  );
}

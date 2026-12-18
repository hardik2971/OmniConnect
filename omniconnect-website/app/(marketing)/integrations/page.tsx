import Link from "next/link";
import type { Metadata } from "next";
import { buildMetadata } from "@/lib/seo";
import { integrations, integrationCategories } from "@/content/integrations";
import { PageHero } from "@/components/marketing/page-hero";
import { CtaBand } from "@/components/marketing/cta-band";
import { IntegrationTile, Monogram } from "@/components/marketing/integration-tile";
import { ButtonLink } from "@/components/ui/button";
import { Section, SectionHeader } from "@/components/ui/section";
import { LogoMarquee } from "@/components/visuals/logo-marquee";

export const metadata: Metadata = buildMetadata({
  title: "Integrations",
  description:
    "Connect OmniConnect to Instagram, Messenger, Telegram, email, Twilio, Exotel, Shopify, WooCommerce, HubSpot, Salesforce, Zoho CRM, Google, Meta Ads, Razorpay, Creem and your own AI keys, or build with the REST API.",
  path: "/integrations",
});

export default function IntegrationsPage() {
  const cats = integrationCategories.filter((c) => c !== "All");
  return (
    <>
      <PageHero
        crumbs={[{ name: "Integrations", path: "/integrations" }]}
        title="Your channels and tools, wired into one workspace"
        subtitle="Connect the channels your customers use and the tools your team runs on: stores, CRMs, payments, ads, calendars, phone providers and AI models, plus a REST API for everything else."
        actions={
          <>
            <ButtonLink href="/integrations/library" size="lg">
              Browse the library
            </ButtonLink>
            <ButtonLink href="/integrations/overview" variant="outline-light" size="lg">
              How integrations work
            </ButtonLink>
          </>
        }
        visual={
          <div className="grid grid-cols-4 gap-3" aria-hidden>
            {integrations.slice(0, 12).map((i, idx) => (
              <div
                key={i.slug}
                className="glass flex aspect-square items-center justify-center rounded-3xl [animation:page-in_.6s_cubic-bezier(.22,1,.36,1)_both]"
                style={{ animationDelay: `${idx * 50}ms` }}
              >
                <Monogram name={i.name} color={i.color} className="size-11 sm:size-14" />
              </div>
            ))}
          </div>
        }
      />
      <section className="border-b border-line bg-white py-12">
        <LogoMarquee />
      </section>
      <Section>
        <SectionHeader title="Most popular" />
        <div className="mt-12 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
          {integrations
            .filter((i) => i.popular)
            .map((i) => (
              <IntegrationTile key={i.slug} integration={i} />
            ))}
        </div>
      </Section>
      <Section tone="white">
        <SectionHeader title="By category" />
        <ul className="mt-12 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
          {cats.map((c) => {
            const items = integrations.filter((i) => i.category === c);
            return (
              <li key={c} className="bubble border border-line bg-paper p-6">
                <h3 className="text-xl font-semibold">{c}</h3>
                <ul className="mt-2">
                  {items.map((i) => (
                    <li key={i.slug}>
                      <Link href={`/integrations/${i.slug}`} className="inline-flex min-h-10 items-center text-muted hover:text-brand-600">
                        {i.name}
                      </Link>
                    </li>
                  ))}
                </ul>
              </li>
            );
          })}
        </ul>
      </Section>
      <CtaBand refName="integrations-cta" title="Don't see your tool? Our API connects to anything." body="Use webhooks and the REST API, or ask us about a native integration." />
    </>
  );
}

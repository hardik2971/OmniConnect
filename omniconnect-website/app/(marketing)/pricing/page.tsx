import Link from "next/link";
import type { Metadata } from "next";
import { buildMetadata, softwareLd } from "@/lib/seo";
import { planOffers, pricingFaqs } from "@/content/plans";
import { PageHero } from "@/components/marketing/page-hero";
import { PricingCards } from "@/components/marketing/pricing-cards";
import { ComparisonTable } from "@/components/marketing/comparison-table";
import { Faq } from "@/components/marketing/faq";
import { CtaBand } from "@/components/marketing/cta-band";
import { Section, SectionHeader } from "@/components/ui/section";
import { Container } from "@/components/ui/container";
import { JsonLd } from "@/components/ui/json-ld";

export const metadata: Metadata = buildMetadata({
  title: "Pricing",
  description:
    "One OmniConnect plan with every feature: US$10.99 a month or US$109 a year (₹1,000 or ₹10,000 in India). 14-day free trial, no card required.",
  path: "/pricing",
});

const metaRates = [
  { category: "Marketing", use: "Offers, launches, re-engagement", price: "≈ ₹0.78" },
  { category: "Utility", use: "Order updates, reminders, alerts", price: "≈ ₹0.115" },
  { category: "Authentication", use: "One-time passwords", price: "≈ ₹0.115" },
  { category: "Service", use: "Replies within 24 hours of a customer message", price: "Free" },
];

export default function PricingPage() {
  return (
    <>
      <JsonLd data={softwareLd(planOffers)} />
      <PageHero
        compact
        crumbs={[{ name: "Pricing", path: "/pricing" }]}
        title="One plan. Every feature. No surprises."
        subtitle="WhatsApp and every other channel in one inbox, plus calls, campaigns, chatbots, AI, ads, commerce and CRM for your whole team. Try it free for 14 days, no card required."
      />
      <section className="-mt-px bg-paper pt-16 pb-20 sm:pb-28">
        <Container>
          <PricingCards refName="pricing-page" />
        </Container>
      </section>

      <Section id="compare" tone="white">
        <SectionHeader title="Everything included" lead="The Pro plan and every trial include every feature below. Phone, SMS, ad and AI-key charges are billed by those providers." />
        <div className="mt-12">
          <ComparisonTable />
        </div>
      </Section>

      <Section>
        <div className="grid gap-12 lg:grid-cols-[1fr_1.3fr]">
          <SectionHeader
            title="Meta messaging charges, billed by Meta"
            lead="Meta charges for template messages by category and country, and bills them to your own WhatsApp Business Account. OmniConnect adds no markup. Indicative rates for India:"
          />
          <div className="overflow-hidden rounded-[1.75rem] border border-line bg-white">
            <table className="w-full text-left">
              <caption className="sr-only">Indicative Meta per-message rates for India</caption>
              <thead>
                <tr className="border-b border-line bg-paper text-sm text-muted">
                  <th scope="col" className="p-4 font-semibold">Category</th>
                  <th scope="col" className="hidden p-4 font-semibold sm:table-cell">Used for</th>
                  <th scope="col" className="p-4 text-right font-semibold">Per message</th>
                </tr>
              </thead>
              <tbody>
                {metaRates.map((r) => (
                  <tr key={r.category} className="border-t border-line/70">
                    <th scope="row" className="p-4 font-semibold">{r.category}</th>
                    <td className="hidden p-4 text-muted sm:table-cell">{r.use}</td>
                    <td className="p-4 text-right font-display font-semibold">{r.price}</td>
                  </tr>
                ))}
              </tbody>
            </table>
            <p className="border-t border-line p-4 text-xs text-muted">Rates are set by Meta and change from time to time. Check Meta&apos;s WhatsApp pricing page for current rates.</p>
          </div>
        </div>
      </Section>

      <Section id="faq" tone="white">
        <div className="grid gap-12 lg:grid-cols-[1fr_1.6fr]">
          <SectionHeader
            title="Pricing questions"
            lead={
              <>
                Rolling out across several teams? <Link href="/contact-sales" className="font-semibold text-brand-600 underline underline-offset-4">Talk to sales</Link>.
              </>
            }
          />
          <Faq items={pricingFaqs} />
        </div>
      </Section>

      <CtaBand refName="pricing-cta" title="Try every feature free for 14 days." />
    </>
  );
}

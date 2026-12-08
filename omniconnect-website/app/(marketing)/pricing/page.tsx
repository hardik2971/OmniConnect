import Link from "next/link";
import type { Metadata } from "next";
import { buildMetadata, softwareLd } from "@/lib/seo";
import { plans, pricingFaqs } from "@/content/plans";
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
    "OmniConnect plans start at ₹1,599 a month billed yearly. Compare Starter, Growth, Pro and Enterprise. 14-day free trial, no card required, and Meta charges at cost.",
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
      <JsonLd data={softwareLd(plans.filter((p) => p.monthly).map((p) => ({ name: p.name, price: p.monthly! })))} />
      <PageHero
        compact
        crumbs={[{ name: "Pricing", path: "/pricing" }]}
        title="Pricing that makes sense on day one and day one thousand"
        subtitle="Every plan includes the official WhatsApp Business API, a shared inbox and unlimited campaigns. Try any plan free for 14 days."
      />
      <section className="-mt-px bg-paper pt-16 pb-20 sm:pb-28">
        <Container>
          <PricingCards refName="pricing-page" />
        </Container>
      </section>

      <Section id="compare" tone="white">
        <SectionHeader title="Compare plans" lead="Everything in each plan, side by side." />
        <div className="mt-12">
          <ComparisonTable />
        </div>
      </Section>

      <Section>
        <div className="grid gap-12 lg:grid-cols-[1fr_1.3fr]">
          <SectionHeader
            title="Meta messaging charges, at cost"
            lead="Meta bills template messages by category and country. We pass these through from a prepaid wallet with no markup. Indicative rates for India:"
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
            <p className="border-t border-line p-4 text-xs text-muted">Rates are set by Meta and change from time to time. Your dashboard always shows current prices.</p>
          </div>
        </div>
      </Section>

      <Section id="faq" tone="white">
        <div className="grid gap-12 lg:grid-cols-[1fr_1.6fr]">
          <SectionHeader
            title="Pricing questions"
            lead={
              <>
                Need a custom quote? <Link href="/contact-sales" className="font-semibold text-brand-600 underline underline-offset-4">Talk to sales</Link>.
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

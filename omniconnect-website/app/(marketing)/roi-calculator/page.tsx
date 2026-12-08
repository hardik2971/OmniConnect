import type { Metadata } from "next";
import { buildMetadata } from "@/lib/seo";
import { PageHero } from "@/components/marketing/page-hero";
import { RoiCalculator } from "@/components/marketing/roi-calculator";
import { Section } from "@/components/ui/section";

export const metadata: Metadata = buildMetadata({
  title: "WhatsApp ROI calculator",
  description: "Estimate the extra revenue and support savings WhatsApp automation could bring your business with OmniConnect's free ROI calculator.",
  path: "/roi-calculator",
});

export default function RoiCalculatorPage() {
  return (
    <>
      <PageHero
        compact
        crumbs={[{ name: "ROI calculator", path: "/roi-calculator" }]}
        title="What is WhatsApp worth to your business?"
        subtitle="Move the sliders to match your numbers. The estimate updates as you go."
      />
      <Section>
        <RoiCalculator />
      </Section>
    </>
  );
}

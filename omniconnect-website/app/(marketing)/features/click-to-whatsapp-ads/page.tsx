import type { Metadata } from "next";
import { buildMetadata } from "@/lib/seo";
import { getFeature } from "@/content/features";
import { FeaturePage } from "@/components/marketing/feature-page";
import { CtwaFunnel } from "@/components/marketing/feature-extras";

const feature = getFeature("click-to-whatsapp-ads")!;

export const metadata: Metadata = buildMetadata({
  title: feature.metaTitle,
  description: feature.metaDescription,
  path: "/features/click-to-whatsapp-ads",
});

export default function ClickToWhatsappAdsPage() {
  return (
    <FeaturePage feature={feature}>
      <CtwaFunnel />
    </FeaturePage>
  );
}

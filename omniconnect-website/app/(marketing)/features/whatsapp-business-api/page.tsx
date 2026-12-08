import type { Metadata } from "next";
import { buildMetadata } from "@/lib/seo";
import { getFeature } from "@/content/features";
import { FeaturePage } from "@/components/marketing/feature-page";
import { ApiVsApp } from "@/components/marketing/feature-extras";

const feature = getFeature("whatsapp-business-api")!;

export const metadata: Metadata = buildMetadata({
  title: feature.metaTitle,
  description: feature.metaDescription,
  path: "/features/whatsapp-business-api",
});

export default function WhatsappBusinessApiPage() {
  return (
    <FeaturePage feature={feature}>
      <ApiVsApp />
    </FeaturePage>
  );
}

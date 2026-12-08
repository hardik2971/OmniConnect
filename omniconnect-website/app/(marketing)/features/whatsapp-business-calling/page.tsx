import type { Metadata } from "next";
import { buildMetadata } from "@/lib/seo";
import { getFeature } from "@/content/features";
import { FeaturePage } from "@/components/marketing/feature-page";
import { CallFlow } from "@/components/marketing/feature-extras";

const feature = getFeature("whatsapp-business-calling")!;

export const metadata: Metadata = buildMetadata({
  title: feature.metaTitle,
  description: feature.metaDescription,
  path: "/features/whatsapp-business-calling",
});

export default function WhatsappBusinessCallingPage() {
  return (
    <FeaturePage feature={feature}>
      <CallFlow />
    </FeaturePage>
  );
}

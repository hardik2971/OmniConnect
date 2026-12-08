import type { Metadata } from "next";
import { buildMetadata } from "@/lib/seo";
import { getFeature } from "@/content/features";
import { FeaturePage } from "@/components/marketing/feature-page";
import { HandoffRules } from "@/components/marketing/feature-extras";

const feature = getFeature("whatsapp-chatbot")!;

export const metadata: Metadata = buildMetadata({
  title: feature.metaTitle,
  description: feature.metaDescription,
  path: "/features/whatsapp-chatbot",
});

export default function WhatsappChatbotPage() {
  return (
    <FeaturePage feature={feature}>
      <HandoffRules />
    </FeaturePage>
  );
}

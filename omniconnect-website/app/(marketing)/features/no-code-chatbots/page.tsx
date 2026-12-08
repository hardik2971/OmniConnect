import type { Metadata } from "next";
import { buildMetadata } from "@/lib/seo";
import { getFeature } from "@/content/features";
import { FeaturePage } from "@/components/marketing/feature-page";
import { TemplateStrip } from "@/components/marketing/feature-extras";

const feature = getFeature("no-code-chatbots")!;

export const metadata: Metadata = buildMetadata({
  title: feature.metaTitle,
  description: feature.metaDescription,
  path: "/features/no-code-chatbots",
});

export default function NoCodeChatbotsPage() {
  return (
    <FeaturePage feature={feature}>
      <TemplateStrip />
    </FeaturePage>
  );
}

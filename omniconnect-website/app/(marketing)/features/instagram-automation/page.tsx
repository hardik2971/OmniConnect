import type { Metadata } from "next";
import { buildMetadata } from "@/lib/seo";
import { getFeature } from "@/content/features";
import { FeaturePage } from "@/components/marketing/feature-page";
import { InstagramUseCases } from "@/components/marketing/feature-extras";

const feature = getFeature("instagram-automation")!;

export const metadata: Metadata = buildMetadata({
  title: feature.metaTitle,
  description: feature.metaDescription,
  path: "/features/instagram-automation",
});

export default function InstagramAutomationPage() {
  return (
    <FeaturePage feature={feature}>
      <InstagramUseCases />
    </FeaturePage>
  );
}

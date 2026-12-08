import type { Metadata } from "next";
import { buildMetadata } from "@/lib/seo";
import { getFeature } from "@/content/features";
import { FeaturePage } from "@/components/marketing/feature-page";
import { SegmentExamples } from "@/components/marketing/feature-extras";

const feature = getFeature("campaigns")!;

export const metadata: Metadata = buildMetadata({
  title: feature.metaTitle,
  description: feature.metaDescription,
  path: "/features/campaigns",
});

export default function CampaignsPage() {
  return (
    <FeaturePage feature={feature}>
      <SegmentExamples />
    </FeaturePage>
  );
}

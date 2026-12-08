import type { Metadata } from "next";
import { buildMetadata } from "@/lib/seo";
import { getFeature } from "@/content/features";
import { FeaturePage } from "@/components/marketing/feature-page";
import { InboxConversationDemo } from "@/components/marketing/feature-extras";

const feature = getFeature("team-inbox")!;

export const metadata: Metadata = buildMetadata({
  title: feature.metaTitle,
  description: feature.metaDescription,
  path: "/features/team-inbox",
});

export default function TeamInboxPage() {
  return (
    <FeaturePage feature={feature}>
      <InboxConversationDemo />
    </FeaturePage>
  );
}

import type { Metadata } from "next";
import { buildMetadata } from "@/lib/seo";
import { getSolution } from "@/content/solutions";
import { SolutionPage } from "@/components/marketing/solution-page";
import { FeatureVisualView } from "@/components/visuals/feature-visuals";

const solution = getSolution("support")!;

export const metadata: Metadata = buildMetadata({
  title: solution.metaTitle,
  description: solution.metaDescription,
  path: "/solutions/support",
});

export default function SupportSolutionPage() {
  return <SolutionPage solution={solution} visual={<FeatureVisualView visual="omnichannel" />} />;
}

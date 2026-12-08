import type { Metadata } from "next";
import { buildMetadata } from "@/lib/seo";
import { getSolution } from "@/content/solutions";
import { SolutionPage } from "@/components/marketing/solution-page";
import { FeatureVisualView } from "@/components/visuals/feature-visuals";

const solution = getSolution("marketing")!;

export const metadata: Metadata = buildMetadata({
  title: solution.metaTitle,
  description: solution.metaDescription,
  path: "/solutions/marketing",
});

export default function MarketingSolutionPage() {
  return <SolutionPage solution={solution} visual={<FeatureVisualView visual="campaign" />} />;
}

import type { Metadata } from "next";
import { notFound } from "next/navigation";
import { buildMetadata } from "@/lib/seo";
import { getSolution, industrySolutions } from "@/content/solutions";
import type { FeatureVisual } from "@/content/features";
import { SolutionPage } from "@/components/marketing/solution-page";
import { FeatureVisualView } from "@/components/visuals/feature-visuals";

/** Industry pages. Team pages (marketing, sales, support) have dedicated routes. */
const visuals: Record<string, FeatureVisual> = {
  ecommerce: "commerce",
  education: "flow",
  healthcare: "automation",
  "real-estate": "ai-agent",
  "financial-services": "analytics",
  travel: "inbox",
};

export function generateStaticParams() {
  return industrySolutions.map((s) => ({ slug: s.slug }));
}

export async function generateMetadata({ params }: PageProps<"/solutions/[slug]">): Promise<Metadata> {
  const { slug } = await params;
  const s = getSolution(slug);
  if (!s) return buildMetadata({ title: "Solution not found", noindex: true });
  return buildMetadata({ title: s.metaTitle, description: s.metaDescription, path: `/solutions/${slug}` });
}

export default async function IndustryPage({ params }: PageProps<"/solutions/[slug]">) {
  const { slug } = await params;
  const s = getSolution(slug);
  if (!s || s.kind !== "industry") notFound();
  return <SolutionPage solution={s} visual={<FeatureVisualView visual={visuals[slug] ?? "inbox"} />} />;
}

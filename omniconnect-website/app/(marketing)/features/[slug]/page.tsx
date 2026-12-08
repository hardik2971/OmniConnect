import type { Metadata } from "next";
import { notFound } from "next/navigation";
import { buildMetadata } from "@/lib/seo";
import { features, getFeature, dedicatedFeatureSlugs } from "@/content/features";
import { FeaturePage } from "@/components/marketing/feature-page";

/** Serves feature slugs that don't have a dedicated route folder. */
export function generateStaticParams() {
  return features.filter((f) => !dedicatedFeatureSlugs.includes(f.slug)).map((f) => ({ slug: f.slug }));
}

export async function generateMetadata({ params }: PageProps<"/features/[slug]">): Promise<Metadata> {
  const { slug } = await params;
  const feature = getFeature(slug);
  if (!feature) return buildMetadata({ title: "Feature not found", noindex: true });
  return buildMetadata({ title: feature.metaTitle, description: feature.metaDescription, path: `/features/${slug}` });
}

export default async function FeatureSlugPage({ params }: PageProps<"/features/[slug]">) {
  const { slug } = await params;
  const feature = getFeature(slug);
  if (!feature || dedicatedFeatureSlugs.includes(slug)) notFound();
  return <FeaturePage feature={feature} />;
}

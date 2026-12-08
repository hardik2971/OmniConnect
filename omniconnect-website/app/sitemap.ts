import type { MetadataRoute } from "next";
import { site } from "@/lib/site";
import { featureSlugs } from "@/content/features";
import { solutionSlugs } from "@/content/solutions";
import { integrationSlugs } from "@/content/integrations";
import { posts } from "@/content/blog";
import { legalSlugs } from "@/content/legal";

/** XML sitemap: static routes plus every data-driven page. */
export default function sitemap(): MetadataRoute.Sitemap {
  const lastModified = new Date(`${site.lastUpdated}T00:00:00Z`);
  const entry = (path: string, priority: number, changeFrequency: "weekly" | "monthly" | "yearly" = "monthly") => ({
    url: `${site.url}${path}`,
    lastModified,
    changeFrequency,
    priority,
  });

  return [
    entry("/", 1, "weekly"),
    entry("/features", 0.9),
    entry("/pricing", 0.9),
    entry("/solutions", 0.8),
    entry("/integrations", 0.8),
    entry("/integrations/library", 0.7),
    entry("/integrations/overview", 0.6),
    entry("/resources/blog", 0.8, "weekly"),
    entry("/resources/customers", 0.7),
    entry("/resources/chatbot-library", 0.6),
    entry("/resources/ebooks", 0.5),
    entry("/roi-calculator", 0.6),
    entry("/book-a-demo", 0.8),
    entry("/contact-sales", 0.7),
    entry("/about", 0.5),
    entry("/careers", 0.5),
    ...featureSlugs.map((s) => entry(`/features/${s}`, 0.7)),
    ...solutionSlugs.map((s) => entry(`/solutions/${s}`, 0.7)),
    ...integrationSlugs.map((s) => entry(`/integrations/${s}`, 0.6)),
    ...posts.map((p) => ({ ...entry(`/resources/blog/${p.slug}`, 0.6), lastModified: new Date(`${p.date}T00:00:00Z`) })),
    ...legalSlugs.map((s) => entry(`/legal/${s}`, 0.3, "yearly")),
  ];
}

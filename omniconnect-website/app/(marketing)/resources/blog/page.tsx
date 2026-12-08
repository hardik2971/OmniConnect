import type { Metadata } from "next";
import { buildMetadata } from "@/lib/seo";
import { posts } from "@/content/blog";
import { PageHero } from "@/components/marketing/page-hero";
import { BlogCard } from "@/components/marketing/blog-card";
import { CtaBand } from "@/components/marketing/cta-band";
import { Section } from "@/components/ui/section";

export const metadata: Metadata = buildMetadata({
  title: "Blog",
  description: "Playbooks, product guides and customer stories on WhatsApp marketing, sales, support and automation from the OmniConnect team.",
  path: "/resources/blog",
});

export default function BlogPage() {
  const [first, ...rest] = posts;
  return (
    <>
      <PageHero
        compact
        crumbs={[{ name: "Blog", path: "/resources/blog" }]}
        title="Field notes on growing with WhatsApp"
        subtitle="Practical playbooks, product deep dives and stories from teams who sell and support in conversation."
      />
      <Section>
        <div className="grid gap-x-8 gap-y-14 sm:grid-cols-2 lg:grid-cols-3">
          <BlogCard post={first} featured priority />
          {rest.map((p) => (
            <BlogCard key={p.slug} post={p} />
          ))}
        </div>
      </Section>
      <CtaBand refName="blog-cta" />
    </>
  );
}

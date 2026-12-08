import Image from "next/image";
import type { Metadata } from "next";
import { notFound } from "next/navigation";
import { buildMetadata, articleLd } from "@/lib/seo";
import { posts, getPost, relatedPosts, formatDate, type BlogBlock } from "@/content/blog";
import { PageHero } from "@/components/marketing/page-hero";
import { BlogCard } from "@/components/marketing/blog-card";
import { CtaBand } from "@/components/marketing/cta-band";
import { Container } from "@/components/ui/container";
import { Section, SectionHeader } from "@/components/ui/section";
import { JsonLd } from "@/components/ui/json-ld";

export function generateStaticParams() {
  return posts.map((p) => ({ slug: p.slug }));
}

export async function generateMetadata({ params }: PageProps<"/resources/blog/[slug]">): Promise<Metadata> {
  const { slug } = await params;
  const post = getPost(slug);
  if (!post) return buildMetadata({ title: "Article not found", noindex: true });
  return buildMetadata({ title: post.title, description: post.excerpt, path: `/resources/blog/${slug}`, type: "article" });
}

function Block({ block }: { block: BlogBlock }) {
  switch (block.t) {
    case "h2":
      return <h2>{block.text}</h2>;
    case "h3":
      return <h3>{block.text}</h3>;
    case "p":
      return <p>{block.text}</p>;
    case "ul":
      return (
        <ul>
          {block.items.map((i) => (
            <li key={i}>{i}</li>
          ))}
        </ul>
      );
    case "ol":
      return (
        <ol>
          {block.items.map((i) => (
            <li key={i}>{i}</li>
          ))}
        </ol>
      );
    case "quote":
      return <blockquote>{block.text}</blockquote>;
    case "callout":
      return <aside className="bubble mt-8 border border-brand-100 bg-brand-50 p-6 font-medium text-ink">{block.text}</aside>;
  }
}

export default async function BlogPostPage({ params }: PageProps<"/resources/blog/[slug]">) {
  const { slug } = await params;
  const post = getPost(slug);
  if (!post) notFound();
  const related = relatedPosts(slug);
  const path = `/resources/blog/${slug}`;

  return (
    <>
      <JsonLd data={articleLd({ title: post.title, description: post.excerpt, path, date: post.date, author: post.author.name })} />
      <PageHero
        compact
        crumbs={[
          { name: "Blog", path: "/resources/blog" },
          { name: post.category, path },
        ]}
        title={post.title}
        subtitle={post.excerpt}
      >
        <p className="mt-8 text-sm text-white/65">
          By <span className="font-semibold text-white">{post.author.name}</span>, {post.author.role}. <time dateTime={post.date}>{formatDate(post.date)}</time>, {post.readTime}
        </p>
      </PageHero>
      <article id="top" className="bg-paper pb-20">
        <Container className="max-w-3xl">
          <div className="bubble relative -mt-10 aspect-[1200/630] overflow-hidden shadow-[0_30px_80px_-40px_rgb(5_43_38/0.6)] sm:-mt-14">
            <Image src={`/blog/${post.slug}.svg`} alt="" fill priority sizes="(min-width: 768px) 768px, 100vw" className="object-cover" />
          </div>
          <div className="prose-oc mt-12">
            {post.body.map((b, i) => (
              <Block key={i} block={b} />
            ))}
          </div>
        </Container>
      </article>
      {related.length > 0 && (
        <Section tone="white">
          <SectionHeader title="Keep reading" />
          <div className="mt-10 grid gap-8 sm:grid-cols-2 lg:grid-cols-3">
            {related.map((p) => (
              <BlogCard key={p.slug} post={p} />
            ))}
          </div>
        </Section>
      )}
      <CtaBand refName={`blog-${slug}`} />
    </>
  );
}

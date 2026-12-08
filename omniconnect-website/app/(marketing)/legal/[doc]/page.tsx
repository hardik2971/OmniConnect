import Link from "next/link";
import type { Metadata } from "next";
import { notFound } from "next/navigation";
import { buildMetadata } from "@/lib/seo";
import { site } from "@/lib/site";
import { legalDocs, getLegalDoc } from "@/content/legal";
import { formatDate } from "@/content/blog";
import { PageHero } from "@/components/marketing/page-hero";
import { Container } from "@/components/ui/container";
import { cn } from "@/lib/utils";

export function generateStaticParams() {
  return legalDocs.map((d) => ({ doc: d.slug }));
}

export async function generateMetadata({ params }: PageProps<"/legal/[doc]">): Promise<Metadata> {
  const { doc } = await params;
  const d = getLegalDoc(doc);
  if (!d) return buildMetadata({ title: "Not found", noindex: true });
  return buildMetadata({ title: d.title, description: d.summary, path: `/legal/${doc}` });
}

export default async function LegalPage({ params }: PageProps<"/legal/[doc]">) {
  const { doc } = await params;
  const d = getLegalDoc(doc);
  if (!d) notFound();
  return (
    <>
      <PageHero compact crumbs={[{ name: d.title, path: `/legal/${doc}` }]} title={d.title} subtitle={d.summary}>
        <p className="mt-6 text-sm text-white/60">Last updated {formatDate(site.lastUpdated)}</p>
      </PageHero>
      <section className="bg-paper py-16 sm:py-20">
        <Container className="grid gap-12 lg:grid-cols-[14rem_1fr]">
          <nav aria-label="Legal documents" className="lg:sticky lg:top-28 lg:self-start">
            <ul className="flex flex-wrap gap-2 lg:flex-col">
              {legalDocs.map((l) => (
                <li key={l.slug}>
                  <Link
                    href={`/legal/${l.slug}`}
                    aria-current={l.slug === doc ? "page" : undefined}
                    className={cn("block rounded-full px-4 py-2 text-sm font-medium", l.slug === doc ? "bg-lagoon-900 text-white" : "text-muted hover:bg-white hover:text-ink")}
                  >
                    {l.title}
                  </Link>
                </li>
              ))}
            </ul>
          </nav>
          <article className="prose-oc max-w-3xl">
            {d.sections.map((s) => (
              <section key={s.heading}>
                <h2>{s.heading}</h2>
                {s.paragraphs.map((p) => (
                  <p key={p}>{p}</p>
                ))}
                {s.list && (
                  <ul>
                    {s.list.map((li) => (
                      <li key={li}>{li}</li>
                    ))}
                  </ul>
                )}
              </section>
            ))}
            <p className="mt-12 text-sm text-muted">
              Questions about this document? Email {site.contactEmail}. {site.legalName}, {site.address}.
            </p>
          </article>
        </Container>
      </section>
    </>
  );
}

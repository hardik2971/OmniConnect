import Link from "next/link";
import type { Metadata } from "next";
import { notFound } from "next/navigation";
import { buildMetadata } from "@/lib/seo";
import { getSignupUrl } from "@/lib/site";
import { integrations, getIntegration } from "@/content/integrations";
import { PageHero } from "@/components/marketing/page-hero";
import { CtaBand } from "@/components/marketing/cta-band";
import { IntegrationTile, Monogram } from "@/components/marketing/integration-tile";
import { ButtonLink } from "@/components/ui/button";
import { Section, SectionHeader } from "@/components/ui/section";
import { CheckList } from "@/components/ui/check-list";
import { LogoMark } from "@/components/ui/icons";

export function generateStaticParams() {
  return integrations.map((i) => ({ slug: i.slug }));
}

export async function generateMetadata({ params }: PageProps<"/integrations/[slug]">): Promise<Metadata> {
  const { slug } = await params;
  const i = getIntegration(slug);
  if (!i) return buildMetadata({ title: "Integration not found", noindex: true });
  return buildMetadata({
    title: i.headline ?? `${i.name} integration`,
    description: `${i.blurb} ${i.description}`.slice(0, 158),
    path: `/integrations/${slug}`,
  });
}

export default async function IntegrationPage({ params }: PageProps<"/integrations/[slug]">) {
  const { slug } = await params;
  const integration = getIntegration(slug);
  if (!integration) notFound();
  const related = integrations.filter((i) => i.category === integration.category && i.slug !== slug).slice(0, 3);

  return (
    <>
      <PageHero
        crumbs={[
          { name: "Integrations", path: "/integrations" },
          { name: integration.name, path: `/integrations/${slug}` },
        ]}
        kicker={integration.category}
        title={integration.headline ?? `${integration.name} and OmniConnect, working together`}
        subtitle={integration.description}
        actions={
          <>
            <ButtonLink href={getSignupUrl({ ref: `integration-${slug}` })} size="lg">
              Connect {integration.name}
            </ButtonLink>
            <ButtonLink href="/book-a-demo" variant="outline-light" size="lg">
              See it in a demo
            </ButtonLink>
          </>
        }
        visual={
          <div className="flex items-center justify-center gap-4 sm:gap-8" aria-hidden>
            <div className="glass flex size-28 items-center justify-center rounded-[2rem] sm:size-36">
              <Monogram name={integration.name} color={integration.color} className="size-16 rounded-3xl text-2xl sm:size-20" />
            </div>
            <div className="flex gap-1.5">
              {[0, 1, 2, 3].map((d) => (
                <span key={d} className="size-2 animate-pulse rounded-full bg-brand-300" style={{ animationDelay: `${d * 0.2}s` }} />
              ))}
            </div>
            <div className="glass flex size-28 items-center justify-center rounded-[2rem] sm:size-36">
              <LogoMark className="size-16 sm:size-20" />
            </div>
          </div>
        }
      />
      <Section>
        <div className="grid gap-12 lg:grid-cols-[1fr_1.2fr]">
          <SectionHeader title="What you can do" lead={integration.blurb} />
          <div>
            <CheckList items={integration.capabilities} className="text-lg" />
            {integration.requires && (
              <p className="mt-8 rounded-3xl border border-dashed border-brand-300 bg-brand-50 p-5 leading-relaxed text-muted">
                <span className="font-semibold text-ink">What you need: </span>
                {integration.requires}
              </p>
            )}
          </div>
        </div>
      </Section>
      <Section tone="white">
        <SectionHeader title="Set up in three steps" />
        <ol className="mt-10 grid gap-4 md:grid-cols-3">
          {(
            integration.setup ?? [
              ["Open Integrations", "In OmniConnect, open Connectors, then Integrations."],
              [`Connect ${integration.name}`, "Sign in or enter your account details and approve access."],
              ["Put it to work", "Use it in the inbox, chatbots, rules and campaigns."],
            ]
          ).map(([t, b], i) => (
            <li key={t} className="bubble border border-line bg-paper p-6">
              <span className="font-display text-sm font-semibold text-brand-600">Step {i + 1}</span>
              <h3 className="mt-2 text-lg font-semibold">{t}</h3>
              <p className="mt-1 text-muted">{b}</p>
            </li>
          ))}
        </ol>
      </Section>
      {related.length > 0 && (
        <Section>
          <div className="flex flex-wrap items-end justify-between gap-4">
            <SectionHeader title={`More ${integration.category.toLowerCase()} integrations`} />
            <Link href="/integrations/library" className="inline-flex min-h-10 items-center font-semibold text-brand-600 underline-offset-4 hover:underline">
              See all integrations
            </Link>
          </div>
          <div className="mt-10 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
            {related.map((i) => (
              <IntegrationTile key={i.slug} integration={i} />
            ))}
          </div>
        </Section>
      )}
      <CtaBand refName={`integration-${slug}-cta`} />
    </>
  );
}

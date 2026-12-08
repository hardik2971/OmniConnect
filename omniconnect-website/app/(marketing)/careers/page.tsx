import type { Metadata } from "next";
import { buildMetadata } from "@/lib/seo";
import { site } from "@/lib/site";
import { openRoles, careerPerks } from "@/content/resources";
import { PageHero } from "@/components/marketing/page-hero";
import { ButtonLink } from "@/components/ui/button";
import { Section, SectionHeader } from "@/components/ui/section";
import { Reveal } from "@/components/ui/reveal";
import { JsonLd } from "@/components/ui/json-ld";

export const metadata: Metadata = buildMetadata({
  title: "Careers",
  description: "Join OmniConnect and help millions of businesses talk to their customers better. Open roles in engineering, design, sales, customer success and marketing.",
  path: "/careers",
});

export default function CareersPage() {
  return (
    <>
      <JsonLd
        data={openRoles.map((r) => ({
          "@context": "https://schema.org",
          "@type": "JobPosting",
          title: r.title,
          employmentType: "FULL_TIME",
          datePosted: site.lastUpdated,
          hiringOrganization: { "@type": "Organization", name: site.name, sameAs: site.url },
          jobLocation: { "@type": "Place", address: { "@type": "PostalAddress", addressLocality: r.location, addressCountry: "IN" } },
          description: `${r.title} on the ${r.team} team at ${site.name}.`,
        }))}
      />
      <PageHero
        crumbs={[{ name: "Careers", path: "/careers" }]}
        title="Help businesses everywhere have better conversations"
        subtitle="We're a small, senior team in Bengaluru building software that thousands of businesses use every day. If you like ownership and short feedback loops, you'll like it here."
        actions={
          <ButtonLink href="#roles" size="lg">
            See open roles
          </ButtonLink>
        }
      />
      <Section>
        <SectionHeader title="What you get" />
        <div className="mt-12 grid gap-5 sm:grid-cols-2 lg:grid-cols-4">
          {careerPerks.map((p, i) => (
            <Reveal key={p.title} delay={i * 0.06} className="bubble border border-line bg-white p-7">
              <h3 className="text-xl font-semibold">{p.title}</h3>
              <p className="mt-2 text-muted">{p.body}</p>
            </Reveal>
          ))}
        </div>
      </Section>
      <Section id="roles" tone="white">
        <SectionHeader title={`${openRoles.length} open roles`} />
        <ul className="mt-12 divide-y divide-line border-y border-line">
          {openRoles.map((r) => (
            <li key={r.title} className="flex flex-col gap-3 py-6 sm:flex-row sm:items-center sm:justify-between">
              <div>
                <h3 className="text-xl font-semibold">{r.title}</h3>
                <p className="mt-1 text-muted">
                  {r.team}, {r.location}
                </p>
              </div>
              <a href={`mailto:careers@omniconnect.example?subject=${encodeURIComponent(r.title)}`} className="font-semibold text-brand-600 underline-offset-4 hover:underline">
                Apply by email
              </a>
            </li>
          ))}
        </ul>
        <p className="mt-8 text-muted">Don&apos;t see your role? Write to careers@omniconnect.example and tell us what you&apos;d build.</p>
      </Section>
    </>
  );
}

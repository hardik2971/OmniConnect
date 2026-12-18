import type { Metadata } from "next";
import { buildMetadata } from "@/lib/seo";
import { PageHero } from "@/components/marketing/page-hero";
import { IntegrationsDirectory } from "@/components/marketing/integrations-directory";
import { CtaBand } from "@/components/marketing/cta-band";
import { Section } from "@/components/ui/section";

export const metadata: Metadata = buildMetadata({
  title: "Integration library",
  description: "Search every OmniConnect integration by name or category: channels, voice and SMS, e-commerce, CRM, payments, advertising, productivity, AI and developer tools.",
  path: "/integrations/library",
});

export default function IntegrationLibraryPage() {
  return (
    <>
      <PageHero
        compact
        crumbs={[
          { name: "Integrations", path: "/integrations" },
          { name: "Library", path: "/integrations/library" },
        ]}
        title="Integration library"
        subtitle="Filter by category or search by name. Every integration is switched on from your OmniConnect workspace."
      />
      <Section>
        <IntegrationsDirectory />
      </Section>
      <CtaBand refName="library-cta" />
    </>
  );
}

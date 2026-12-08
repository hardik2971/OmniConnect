import type { Metadata } from "next";
import { Plug, Workflow, Webhook } from "lucide-react";
import { buildMetadata } from "@/lib/seo";
import { PageHero } from "@/components/marketing/page-hero";
import { CtaBand } from "@/components/marketing/cta-band";
import { ButtonLink } from "@/components/ui/button";
import { Section, SectionHeader } from "@/components/ui/section";
import { Reveal } from "@/components/ui/reveal";
import { CheckList } from "@/components/ui/check-list";
import { FeatureVisualView } from "@/components/visuals/feature-visuals";

export const metadata: Metadata = buildMetadata({
  title: "Integrations overview",
  description: "How OmniConnect connects to your stack: native apps, automation platforms like Zapier and Make, and a REST API with signed webhooks.",
  path: "/integrations/overview",
});

const layers = [
  { icon: Plug, title: "Native integrations", body: "One-click apps for Shopify, HubSpot, Razorpay, Google Sheets and more. Data syncs both ways and triggers are ready to use in workflows." },
  { icon: Workflow, title: "Zapier and Make", body: "Connect thousands of other tools with OmniConnect triggers and actions, without writing code." },
  { icon: Webhook, title: "REST API and webhooks", body: "Send messages, manage contacts and templates, and subscribe to events from your own systems." },
];

export default function IntegrationsOverviewPage() {
  return (
    <>
      <PageHero
        crumbs={[
          { name: "Integrations", path: "/integrations" },
          { name: "Overview", path: "/integrations/overview" },
        ]}
        title="Three ways to connect OmniConnect to everything else"
        subtitle="Start with a native integration, reach further with Zapier or Make, and build exactly what you need with the API."
        actions={
          <ButtonLink href="/integrations/library" size="lg">
            Browse the library
          </ButtonLink>
        }
      />
      <Section>
        <div className="grid gap-5 md:grid-cols-3">
          {layers.map((l, i) => (
            <Reveal key={l.title} delay={i * 0.08} className="bubble border border-line bg-white p-8">
              <l.icon className="size-7 text-brand-600" aria-hidden />
              <h2 className="mt-6 text-2xl font-semibold">{l.title}</h2>
              <p className="mt-2 leading-relaxed text-muted">{l.body}</p>
            </Reveal>
          ))}
        </div>
      </Section>
      <Section id="api" tone="lagoon">
        <div className="grid items-center gap-14 lg:grid-cols-2">
          <div>
            <SectionHeader dark title="A REST API developers enjoy using" lead="Predictable resources, clear errors and signed webhooks with automatic retries." />
            <CheckList
              dark
              className="mt-8"
              items={["Versioned endpoints for messages, contacts, templates and flows", "Webhooks for message status, replies and flow events", "API keys scoped by permission and workspace", "Sandbox number for development and CI"]}
            />
          </div>
          <FeatureVisualView visual="api" />
        </div>
      </Section>
      <CtaBand refName="overview-cta" />
    </>
  );
}

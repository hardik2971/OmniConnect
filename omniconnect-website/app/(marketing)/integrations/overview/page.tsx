import type { Metadata } from "next";
import { Plug, Sparkles, Webhook } from "lucide-react";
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
  description: "How OmniConnect connects to your stack: native integrations, a choice of AI models, and a public REST API with webhooks.",
  path: "/integrations/overview",
});

const layers = [
  { icon: Plug, title: "Native integrations", body: "Connect Shopify, HubSpot, Google Sheets, Razorpay and Creem from your settings, and use them in chatbots and automations." },
  { icon: Sparkles, title: "AI models", body: "Run the AI agent and AI copywriter on Gemini, OpenAI or Claude, grounded in your own knowledge base." },
  { icon: Webhook, title: "REST API and webhooks", body: "Send messages, manage contacts, templates and campaigns, and subscribe to events from your own systems." },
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
        subtitle="Start with a native integration, pick the AI model you prefer, and build exactly what you need with the API."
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
            <SectionHeader dark title="A REST API developers enjoy using" lead="Predictable resources, scoped API keys and webhooks for the events you care about." />
            <CheckList
              dark
              className="mt-8"
              items={["Endpoints for messages, contacts, conversations, templates and campaigns", "Unlimited webhook endpoints for message and contact events", "API keys scoped by permission", "20 million API calls a month on every subscription"]}
            />
          </div>
          <FeatureVisualView visual="api" />
        </div>
      </Section>
      <CtaBand refName="overview-cta" />
    </>
  );
}

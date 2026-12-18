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
  { icon: Plug, title: "Native integrations", body: "Connect channels like Instagram, Messenger, Telegram, email, Twilio and Exotel, and apps like Shopify, WooCommerce, HubSpot, Salesforce, Zoho CRM, Google, Meta Ads, Razorpay and Creem." },
  { icon: Sparkles, title: "AI models", body: "Use the built-in AI, or add your own OpenAI, Claude, Gemini or other key with monthly spending limits. Every AI feature can run on it." },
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
              items={["Endpoints for messages, contacts, conversations, templates and campaigns", "Webhook endpoints for message and contact events, with delivery logs", "API keys scoped by permission and limited to allowed IPs", "An API reference and request logs inside the app"]}
            />
          </div>
          <FeatureVisualView visual="api" />
        </div>
      </Section>
      <CtaBand refName="overview-cta" />
    </>
  );
}

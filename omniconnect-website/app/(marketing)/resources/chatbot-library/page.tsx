import type { Metadata } from "next";
import { buildMetadata } from "@/lib/seo";
import { getSignupUrl } from "@/lib/site";
import { chatbotTemplates } from "@/content/resources";
import { PageHero } from "@/components/marketing/page-hero";
import { CtaBand } from "@/components/marketing/cta-band";
import { ButtonLink } from "@/components/ui/button";
import { Section, SectionHeader } from "@/components/ui/section";
import { Reveal } from "@/components/ui/reveal";
import { FlowBuilder } from "@/components/visuals/flow-builder";

export const metadata: Metadata = buildMetadata({
  title: "WhatsApp chatbot template library",
  description: "Ready-made WhatsApp chatbot templates for lead qualification, appointment booking, order tracking, COD confirmation, reviews and more. Launch in minutes.",
  path: "/resources/chatbot-library",
});

export default function ChatbotLibraryPage() {
  const categories = Array.from(new Set(chatbotTemplates.map((t) => t.category)));
  return (
    <>
      <PageHero
        crumbs={[{ name: "Chatbot library", path: "/resources/chatbot-library" }]}
        title="Chatbot templates you can launch this afternoon"
        subtitle="Each template is a complete, tested flow. Install it, change the words, connect your tools and go live."
        actions={
          <ButtonLink href={getSignupUrl({ ref: "chatbot-library" })} size="lg">
            Use a template free
          </ButtonLink>
        }
        visual={<FlowBuilder />}
      />
      {categories.map((cat, ci) => (
        <Section key={cat} tone={ci % 2 ? "white" : "paper"} className="py-16 sm:py-20">
          <SectionHeader title={cat} />
          <div className="mt-10 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
            {chatbotTemplates
              .filter((t) => t.category === cat)
              .map((t, i) => (
                <Reveal key={t.name} delay={i * 0.06} className="bubble flex h-full flex-col border border-line bg-white p-6">
                  <div className="flex items-center justify-between">
                    <span className="flex size-11 items-center justify-center rounded-2xl bg-brand-50 text-brand-600">
                      <t.icon className="size-5" aria-hidden />
                    </span>
                    <span className="text-sm text-muted">{t.blocks} blocks</span>
                  </div>
                  <h3 className="mt-5 text-xl font-semibold">{t.name}</h3>
                  <p className="mt-2 flex-1 leading-relaxed text-muted">{t.description}</p>
                  <a href={getSignupUrl({ ref: `template-${t.name.toLowerCase().replace(/\s+/g, "-")}` })} className="mt-5 text-sm font-semibold text-brand-600 underline-offset-4 hover:underline">
                    Install template
                  </a>
                </Reveal>
              ))}
          </div>
        </Section>
      ))}
      <CtaBand refName="chatbot-library-cta" />
    </>
  );
}

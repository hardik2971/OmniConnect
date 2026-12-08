import type { Metadata } from "next";
import { buildMetadata } from "@/lib/seo";
import { PageHero } from "@/components/marketing/page-hero";
import { BookDemoForm } from "@/components/forms/book-demo-form";
import { Section } from "@/components/ui/section";
import { Testimonials } from "@/components/marketing/testimonials";
import { testimonials } from "@/content/home";

export const metadata: Metadata = buildMetadata({
  title: "Book a demo",
  description: "Book a 30-minute OmniConnect demo tailored to your team. See the inbox, campaigns, chatbots, calling and integrations working with your use case.",
  path: "/book-a-demo",
});

/** The agenda is a real sequence, so it is numbered. */
const agenda = [
  "Your goals and current WhatsApp setup",
  "A live walkthrough tailored to your use case",
  "Pricing for your volume and a rollout plan",
];

export default function BookDemoPage() {
  return (
    <>
      <PageHero
        compact
        crumbs={[{ name: "Book a demo", path: "/book-a-demo" }]}
        title="See OmniConnect working for your team, in 30 minutes"
        subtitle="Pick a time and tell us what matters. We'll tailor the demo to your channels, volume and tools."
      >
        <ol className="mt-10 grid gap-3 sm:grid-cols-3">
          {agenda.map((a, i) => (
            <li key={a} className="glass rounded-2xl p-4 text-sm text-white/85">
              <span className="font-display text-xl font-semibold text-brand-300">{i + 1}</span>
              <p className="mt-1">{a}</p>
            </li>
          ))}
        </ol>
      </PageHero>
      <Section>
        <div className="grid gap-12 lg:grid-cols-[1.5fr_1fr]">
          <BookDemoForm />
          <aside>
            <Testimonials items={testimonials.slice(0, 1)} />
          </aside>
        </div>
      </Section>
    </>
  );
}

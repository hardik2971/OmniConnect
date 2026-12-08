import Link from "next/link";
import type { Metadata } from "next";
import { buildMetadata } from "@/lib/seo";
import { ebooks } from "@/content/resources";
import { PageHero } from "@/components/marketing/page-hero";
import { CtaBand } from "@/components/marketing/cta-band";
import { Section } from "@/components/ui/section";
import { Reveal } from "@/components/ui/reveal";
import { LogoMark } from "@/components/ui/icons";

export const metadata: Metadata = buildMetadata({
  title: "Free ebooks and guides",
  description: "Free in-depth guides on WhatsApp marketing, conversational commerce, chatbot design and support operations from OmniConnect.",
  path: "/resources/ebooks",
});

export default function EbooksPage() {
  return (
    <>
      <PageHero
        compact
        crumbs={[{ name: "Ebooks", path: "/resources/ebooks" }]}
        title="Free guides for teams growing on WhatsApp"
        subtitle="Long-form playbooks with benchmarks, templates and checklists you can use straight away."
      />
      <Section>
        <div className="grid gap-8 sm:grid-cols-2">
          {ebooks.map((b, i) => (
            <Reveal key={b.title} delay={(i % 2) * 0.08} className="grid gap-6 sm:grid-cols-[10rem_1fr]">
              <div
                className="relative aspect-[3/4] w-40 overflow-hidden rounded-r-2xl rounded-l-md p-4 text-white shadow-[12px_16px_40px_-16px_rgb(5_43_38/0.6)]"
                style={{ backgroundColor: b.color }}
                aria-hidden
              >
                <span className="absolute inset-y-0 left-2 w-px bg-white/25" />
                <LogoMark className="size-6" />
                <p className="mt-4 font-display text-[0.95rem] leading-tight font-semibold">{b.title}</p>
                <p className="absolute bottom-3 left-4 text-[10px] text-white/70">{b.topic}</p>
              </div>
              <div>
                <p className="text-sm font-semibold text-brand-600">
                  {b.topic}, {b.pages} pages
                </p>
                <h2 className="mt-2 text-2xl font-semibold">{b.title}</h2>
                <p className="mt-2 leading-relaxed text-muted">{b.description}</p>
                <Link href="/contact-sales" className="mt-4 inline-flex min-h-10 items-center font-semibold text-brand-600 underline-offset-4 hover:underline">
                  Request a copy
                </Link>
              </div>
            </Reveal>
          ))}
        </div>
      </Section>
      <CtaBand refName="ebooks-cta" />
    </>
  );
}

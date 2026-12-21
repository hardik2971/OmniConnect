import type { Metadata } from "next";
import { Mail, MapPin, Phone } from "lucide-react";
import { buildMetadata } from "@/lib/seo";
import { site } from "@/lib/site";
import { PageHero } from "@/components/marketing/page-hero";
import { ContactForm } from "@/components/forms/contact-form";
import { Section } from "@/components/ui/section";
import { CheckList } from "@/components/ui/check-list";

export const metadata: Metadata = buildMetadata({
  title: "Contact sales",
  description: "Talk to the OmniConnect sales team about pricing, team rollouts, security, integrations or migrating your WhatsApp number.",
  path: "/contact-sales",
});

export default function ContactSalesPage() {
  return (
    <>
      <PageHero
        compact
        crumbs={[{ name: "Contact sales", path: "/contact-sales" }]}
        title="Talk to a WhatsApp specialist"
        subtitle="Tell us about your team and we'll come back within one business day with answers, pricing and a plan for getting live."
      />
      <Section>
        <div className="grid gap-12 lg:grid-cols-[1.5fr_1fr]">
          <ContactForm />
          <aside className="space-y-10">
            <div>
              <h2 className="text-2xl font-semibold">What to expect</h2>
              <CheckList
                className="mt-5"
                items={["A reply from a specialist, not a bot", "Pricing for your message volume", "A migration plan for your current number", "Security and compliance documents on request"]}
              />
            </div>
            <ul className="space-y-4 text-ink/85">
              <li className="flex items-center gap-3">
                <Mail className="size-5 text-brand-600" aria-hidden />
                <a href={`mailto:${site.salesEmail}`} className="inline-flex min-h-10 items-center break-all hover:text-brand-600">
                  {site.salesEmail}
                </a>
              </li>
              {site.phone && (
                <li className="flex items-center gap-3">
                  <Phone className="size-5 text-brand-600" aria-hidden />
                  <a href={`tel:${site.phone.replace(/\s/g, "")}`} className="inline-flex min-h-10 items-center hover:text-brand-600">
                    {site.phone}
                  </a>
                </li>
              )}
              <li className="flex items-center gap-3">
                <MapPin className="size-5 text-brand-600" aria-hidden /> {site.address}
              </li>
            </ul>
          </aside>
        </div>
      </Section>
    </>
  );
}

import { ButtonLink } from "@/components/ui/button";
import { Container } from "@/components/ui/container";
import { getSignupUrl } from "@/lib/site";

export function CtaBand({
  title = "Your next customer is about to send you a message.",
  body = "Set up OmniConnect in an afternoon. Free for 14 days, no card required.",
  refName = "cta-band",
}: {
  title?: string;
  body?: string;
  refName?: string;
}) {
  return (
    <section className="bg-paper py-20 sm:py-24">
      <Container>
        <div className="lagoon grain bubble relative overflow-hidden px-7 py-14 sm:px-14 sm:py-16">
          <div
            aria-hidden
            className="absolute -right-24 -top-24 size-80 rounded-full bg-[conic-gradient(from_120deg,var(--color-brand-400),var(--color-volt-500),var(--color-brand-400))] opacity-30 blur-3xl"
          />
          <div className="relative grid items-end gap-8 lg:grid-cols-[1.6fr_1fr]">
            <div>
              <h2 className="text-3xl leading-[1.1] font-semibold sm:text-5xl">{title}</h2>
              <p className="mt-4 max-w-xl text-lg text-white/75">{body}</p>
            </div>
            <div className="flex flex-wrap gap-3 lg:justify-end">
              <ButtonLink href={getSignupUrl({ ref: refName })} variant="light" size="lg">
                Start free trial
              </ButtonLink>
              <ButtonLink href="/book-a-demo" variant="outline-light" size="lg">
                Book a demo
              </ButtonLink>
            </div>
          </div>
        </div>
      </Container>
    </section>
  );
}

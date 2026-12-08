import { testimonials } from "@/content/home";
import { Reveal } from "@/components/ui/reveal";

export function Testimonials({ items = testimonials }: { items?: { quote: string; name: string; role: string }[] }) {
  return (
    <div className="grid gap-5 lg:grid-cols-3">
      {items.map((t, i) => (
        <Reveal key={t.name} delay={i * 0.08}>
          <figure className={i === 0 ? "bubble h-full bg-lagoon-900 p-7 text-white" : "bubble h-full border border-line bg-white p-7"}>
            <svg viewBox="0 0 32 24" className={i === 0 ? "h-6 w-8 text-brand-300" : "h-6 w-8 text-brand-500"} fill="currentColor" aria-hidden>
              <path d="M0 24V14C0 6 4.5 1.3 12 0l1.5 3.4C8.8 4.8 6.9 7.6 6.7 11H12v13H0Zm19 0V14c0-8 4.5-12.7 12-14l1 3.4c-4.7 1.4-6.6 4.2-6.8 7.6H31v13H19Z" />
            </svg>
            <blockquote className="mt-5 font-display text-[1.2rem] leading-snug">{t.quote}</blockquote>
            <figcaption className="mt-6">
              <span className="block font-semibold">{t.name}</span>
              <span className={i === 0 ? "text-sm text-white/65" : "text-sm text-muted"}>{t.role}</span>
            </figcaption>
          </figure>
        </Reveal>
      ))}
    </div>
  );
}

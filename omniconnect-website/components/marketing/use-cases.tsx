import { teamUseCases } from "@/content/home";
import { Reveal } from "@/components/ui/reveal";

/** Generic "what teams use it for" cards. No named customers, quotes or invented results. */
export function UseCases({ items = teamUseCases }: { items?: { team: string; title: string; body: string }[] }) {
  return (
    <div className="grid gap-5 lg:grid-cols-3">
      {items.map((u, i) => (
        <Reveal key={u.title} delay={i * 0.08}>
          <article className={i === 0 ? "bubble h-full bg-lagoon-900 p-7 text-white" : "bubble h-full border border-line bg-white p-7"}>
            <p className={i === 0 ? "text-sm font-semibold text-brand-300" : "text-sm font-semibold text-brand-600"}>{u.team}</p>
            <h3 className="mt-4 font-display text-[1.35rem] leading-snug font-semibold">{u.title}</h3>
            <p className={i === 0 ? "mt-3 leading-relaxed text-white/75" : "mt-3 leading-relaxed text-muted"}>{u.body}</p>
          </article>
        </Reveal>
      ))}
    </div>
  );
}

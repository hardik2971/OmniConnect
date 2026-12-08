import { Plus } from "lucide-react";
import { JsonLd } from "@/components/ui/json-ld";
import { faqLd } from "@/lib/seo";
import { cn } from "@/lib/utils";

/** Native <details> accordion: accessible and zero client JS. Emits FAQPage JSON-LD. */
export function Faq({ items, className, withLd = true }: { items: { q: string; a: string }[]; className?: string; withLd?: boolean }) {
  return (
    <div className={cn("divide-y divide-line border-y border-line", className)}>
      {withLd && <JsonLd data={faqLd(items)} />}
      {items.map((f) => (
        <details key={f.q} className="group py-1">
          <summary className="flex cursor-pointer list-none items-center justify-between gap-6 py-5 text-left font-display text-lg font-semibold text-ink [&::-webkit-details-marker]:hidden">
            {f.q}
            <span className="flex size-8 shrink-0 items-center justify-center rounded-full border border-line transition-[transform,background-color] duration-300 group-open:rotate-45 group-open:bg-brand-500 group-open:text-white">
              <Plus className="size-4" aria-hidden />
            </span>
          </summary>
          <p className="max-w-3xl pb-6 leading-relaxed text-muted">{f.a}</p>
        </details>
      ))}
    </div>
  );
}

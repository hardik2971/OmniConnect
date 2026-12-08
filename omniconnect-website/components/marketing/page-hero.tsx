import Link from "next/link";
import type { ReactNode } from "react";
import { ChevronRight } from "lucide-react";
import { Container } from "@/components/ui/container";
import { JsonLd } from "@/components/ui/json-ld";
import { breadcrumbLd } from "@/lib/seo";
import { cn } from "@/lib/utils";

export type Crumb = { name: string; path: string };

/** Dark lagoon page hero used by every inner page. Pass `visual` for a split layout. */
export function PageHero({
  crumbs,
  kicker,
  title,
  subtitle,
  actions,
  visual,
  children,
  compact = false,
}: {
  crumbs?: Crumb[];
  kicker?: string;
  title: ReactNode;
  subtitle?: ReactNode;
  actions?: ReactNode;
  visual?: ReactNode;
  children?: ReactNode;
  compact?: boolean;
}) {
  const trail = crumbs ? [{ name: "Home", path: "/" }, ...crumbs] : undefined;
  return (
    <section className={cn("lagoon grain overflow-hidden", compact ? "pt-32 pb-16 sm:pt-36 sm:pb-20" : "pt-32 pb-20 sm:pt-40 sm:pb-28")}>
      {trail && <JsonLd data={breadcrumbLd(trail)} />}
      <Container className={cn(visual && "grid items-center gap-14 lg:grid-cols-[1.05fr_1fr]")}>
        <div className="max-w-3xl">
          {trail && (
            <nav aria-label="Breadcrumb" className="mb-6">
              <ol className="flex flex-wrap items-center gap-1 text-sm text-white/60">
                {trail.map((c, i) => (
                  <li key={c.path} className="flex items-center gap-1">
                    {i > 0 && <ChevronRight className="size-3.5" aria-hidden />}
                    {i === trail.length - 1 ? (
                      <span aria-current="page" className="text-white/85">
                        {c.name}
                      </span>
                    ) : (
                      <Link href={c.path} className="-my-2.5 inline-block py-2.5 hover:text-white">
                        {c.name}
                      </Link>
                    )}
                  </li>
                ))}
              </ol>
            </nav>
          )}
          {kicker && <p className="mb-4 text-sm font-semibold text-brand-300">{kicker}</p>}
          <h1 className="text-[2.5rem] leading-[1.03] font-semibold text-white sm:text-6xl">{title}</h1>
          {subtitle && <p className="mt-6 max-w-2xl text-lg leading-relaxed text-white/75 sm:text-xl">{subtitle}</p>}
          {actions && <div className="mt-9 flex flex-wrap gap-3">{actions}</div>}
          {children}
        </div>
        {visual && <div className="relative">{visual}</div>}
      </Container>
    </section>
  );
}

import { marqueeBrands } from "@/content/integrations";
import { cn } from "@/lib/utils";

/** Infinite wordmark strip. Pure CSS; pauses on hover and for reduced motion. */
export function LogoMarquee({ dark = false, label = "Works with the tools you already use" }: { dark?: boolean; label?: string }) {
  const row = [...marqueeBrands, ...marqueeBrands];
  return (
    <div className="relative">
      <p className={cn("mb-6 text-center text-sm font-medium", dark ? "text-white/60" : "text-muted")}>{label}</p>
      <div className="group relative overflow-hidden [mask-image:linear-gradient(90deg,transparent,black_12%,black_88%,transparent)]">
        <ul className="flex w-max animate-marquee gap-12 group-hover:[animation-play-state:paused] sm:gap-16" aria-label="Integrations">
          {row.map((name, i) => (
            <li
              key={`${name}-${i}`}
              aria-hidden={i >= marqueeBrands.length}
              className={cn(
                "font-display text-xl font-semibold tracking-tight whitespace-nowrap sm:text-2xl",
                dark ? "text-white/45" : "text-ink/35",
              )}
            >
              {name}
            </li>
          ))}
        </ul>
      </div>
    </div>
  );
}

import Link from "next/link";
import type { Integration } from "@/content/integrations";
import { cn } from "@/lib/utils";

export function Monogram({ name, color, className }: { name: string; color: string; className?: string }) {
  const letters = name
    .split(/[\s&]+/)
    .filter(Boolean)
    .slice(0, 2)
    .map((w) => w[0])
    .join("");
  return (
    <span
      aria-hidden
      className={cn("flex size-12 shrink-0 items-center justify-center rounded-2xl font-display text-lg font-semibold text-white", className)}
      style={{ backgroundColor: color }}
    >
      {letters}
    </span>
  );
}

export function IntegrationTile({ integration }: { integration: Integration }) {
  return (
    <Link
      href={`/integrations/${integration.slug}`}
      className="group bubble flex h-full flex-col border border-line bg-white p-6 transition-[border-color,box-shadow] hover:border-brand-300 hover:shadow-[0_20px_50px_-30px_rgb(5_43_38/0.5)]"
    >
      <div className="flex items-center gap-4">
        <Monogram name={integration.name} color={integration.color} />
        <div>
          <h3 className="text-lg font-semibold">{integration.name}</h3>
          <p className="text-sm text-muted">{integration.category}</p>
        </div>
      </div>
      <p className="mt-4 flex-1 leading-relaxed text-ink/75">{integration.blurb}</p>
      <span className="mt-4 text-sm font-semibold text-brand-600 underline-offset-4 group-hover:underline">View integration</span>
    </Link>
  );
}

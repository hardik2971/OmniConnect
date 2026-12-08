import { cn } from "@/lib/utils";
import { DoubleTick } from "./icons";

/** Bulleted list using the read-receipt tick as the marker. */
export function CheckList({ items, dark = false, className }: { items: string[]; dark?: boolean; className?: string }) {
  return (
    <ul className={cn("space-y-3", className)}>
      {items.map((item) => (
        <li key={item} className="flex gap-3">
          <DoubleTick className={cn("mt-1.5 h-3 w-[18px] shrink-0", dark ? "text-brand-300" : "text-tick")} />
          <span className={dark ? "text-white/85" : "text-ink/85"}>{item}</span>
        </li>
      ))}
    </ul>
  );
}

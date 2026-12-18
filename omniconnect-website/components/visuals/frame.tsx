import { cn } from "@/lib/utils";

/** Device-ish frame shared by the mock UIs. */
export function Frame({ children, className, title }: { children: React.ReactNode; className?: string; title?: string }) {
  return (
    <div className={cn("glass rounded-[2rem] p-2 shadow-[0_40px_100px_-40px_rgb(0_0_0/0.7)]", className)}>
      <div className="overflow-hidden rounded-[1.6rem] bg-white text-ink">
        {title && (
          <div className="flex items-center gap-1.5 border-b border-line px-4 py-2.5">
            <span className="size-2.5 rounded-full bg-line" />
            <span className="size-2.5 rounded-full bg-line" />
            <span className="size-2.5 rounded-full bg-line" />
            <span className="ml-2 text-xs font-semibold text-muted">{title}</span>
          </div>
        )}
        {children}
      </div>
    </div>
  );
}


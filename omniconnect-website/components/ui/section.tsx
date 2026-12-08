import type { ReactNode } from "react";
import { cn } from "@/lib/utils";
import { Container } from "./container";

export function Section({
  id,
  className,
  containerClassName,
  children,
  tone = "paper",
}: {
  id?: string;
  className?: string;
  containerClassName?: string;
  children: ReactNode;
  tone?: "paper" | "white" | "lagoon" | "mint";
}) {
  const tones = {
    paper: "bg-paper",
    white: "bg-white",
    mint: "bg-brand-50",
    lagoon: "lagoon grain",
  };
  return (
    <section id={id} className={cn("py-20 sm:py-28", tones[tone], className)}>
      <Container className={containerClassName}>{children}</Container>
    </section>
  );
}

/** Left-aligned section heading. `kicker` is a short sentence-case context line, used sparingly. */
export function SectionHeader({
  kicker,
  title,
  lead,
  align = "left",
  dark = false,
  className,
  as: Tag = "h2",
}: {
  kicker?: string;
  title: ReactNode;
  lead?: ReactNode;
  align?: "left" | "center";
  dark?: boolean;
  className?: string;
  as?: "h1" | "h2";
}) {
  return (
    <div className={cn("max-w-3xl", align === "center" && "mx-auto text-center", className)}>
      {kicker && (
        <p className={cn("mb-4 text-sm font-semibold", dark ? "text-brand-300" : "text-brand-600")}>{kicker}</p>
      )}
      <Tag
        className={cn(
          "text-[2.1rem] leading-[1.08] font-semibold sm:text-5xl",
          dark ? "text-white" : "text-ink",
        )}
      >
        {title}
      </Tag>
      {lead && (
        <p className={cn("mt-5 max-w-2xl text-lg leading-relaxed", align === "center" && "mx-auto", dark ? "text-white/75" : "text-muted")}>
          {lead}
        </p>
      )}
    </div>
  );
}

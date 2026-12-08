import Link from "next/link";
import type { Metadata } from "next";
import { Header } from "@/components/layout/header";
import { Footer } from "@/components/layout/footer";
import { ButtonLink } from "@/components/ui/button";
import { Container } from "@/components/ui/container";
import { DoubleTick } from "@/components/ui/icons";

export const metadata: Metadata = {
  title: "Page not found",
  robots: { index: false, follow: true },
};

const shortcuts = [
  { label: "All features", href: "/features" },
  { label: "Pricing", href: "/pricing" },
  { label: "Integrations", href: "/integrations" },
  { label: "Blog", href: "/resources/blog" },
];

export default function NotFound() {
  return (
    <>
      <Header />
      <main id="main" className="lagoon grain flex min-h-[85vh] items-center pt-28 pb-20">
        <Container className="grid items-center gap-14 lg:grid-cols-2">
          <div>
            <p className="font-display text-8xl font-bold tracking-tight text-white/15 sm:text-9xl">404</p>
            <h1 className="mt-2 text-4xl font-semibold text-white sm:text-5xl">This page left the chat.</h1>
            <p className="mt-5 max-w-lg text-lg text-white/75">
              The link may be old or mistyped. Head back home, or jump to one of these pages.
            </p>
            <div className="mt-8 flex flex-wrap gap-3">
              <ButtonLink href="/" size="lg">
                Back to home
              </ButtonLink>
              <ButtonLink href="/contact-sales" variant="outline-light" size="lg">
                Contact us
              </ButtonLink>
            </div>
          </div>
          <div className="glass mx-auto w-full max-w-sm space-y-2 rounded-[2rem] p-5" aria-hidden>
            <div className="bubble max-w-[85%] bg-white px-4 py-2.5 text-sm text-ink">Hi, I was looking for a page that should be here?</div>
            <div className="bubble-r ml-auto max-w-[85%] bg-volt-100 px-4 py-2.5 text-sm text-ink">
              It looks like it moved. Here are some places to try:
            </div>
            <div className="grid grid-cols-2 gap-1.5 pt-1">
              {shortcuts.map((s) => (
                <span key={s.href} className="rounded-xl bg-white py-2 text-center text-xs font-semibold text-tick">
                  {s.label}
                </span>
              ))}
            </div>
            <p className="flex items-center justify-end gap-1 pt-1 text-[11px] text-white/60">
              Read <DoubleTick className="h-2.5 w-3.5 text-tick" />
            </p>
          </div>
        </Container>
      </main>
      <nav aria-label="Popular pages" className="sr-only">
        {shortcuts.map((s) => (
          <Link key={s.href} href={s.href}>
            {s.label}
          </Link>
        ))}
      </nav>
      <Footer />
    </>
  );
}

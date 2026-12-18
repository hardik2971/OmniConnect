"use client";

import Link from "next/link";
import { useEffect, useId, useRef, useState } from "react";
import { AnimatePresence, motion, useMotionValueEvent, useScroll } from "framer-motion";
import { ChevronDown, Menu, X } from "lucide-react";
import { navItems, companyLinks, type NavItem } from "@/content/nav";
import { site, getSignupUrl } from "@/lib/site";
import { Logo } from "@/components/ui/icons";
import { buttonClass } from "@/components/ui/button";
import { cn } from "@/lib/utils";

const ease = [0.22, 1, 0.36, 1] as const;

export function Header() {
  const { scrollY } = useScroll();
  const [scrolled, setScrolled] = useState(false);
  const [openMenu, setOpenMenu] = useState<string | null>(null);
  const [mobileOpen, setMobileOpen] = useState(false);
  const closeTimer = useRef<ReturnType<typeof setTimeout> | null>(null);

  useMotionValueEvent(scrollY, "change", (y) => setScrolled(y > 12));

  // Lock page scroll while the mobile drawer is open.
  useEffect(() => {
    if (!mobileOpen) return;
    const prev = document.body.style.overflow;
    document.body.style.overflow = "hidden";
    const onKey = (e: KeyboardEvent) => e.key === "Escape" && setMobileOpen(false);
    window.addEventListener("keydown", onKey);
    return () => {
      document.body.style.overflow = prev;
      window.removeEventListener("keydown", onKey);
    };
  }, [mobileOpen]);

  const solid = scrolled || openMenu !== null;

  const scheduleClose = () => {
    if (closeTimer.current) clearTimeout(closeTimer.current);
    closeTimer.current = setTimeout(() => setOpenMenu(null), 140);
  };
  const cancelClose = () => {
    if (closeTimer.current) clearTimeout(closeTimer.current);
  };

  const active = navItems.find((n) => n.label === openMenu);

  return (
    <header
      className={cn(
        "fixed inset-x-0 top-0 z-50 transition-[background-color,box-shadow,border-color] duration-300",
        solid
          ? "border-b border-line/80 bg-white/80 shadow-[0_8px_30px_-20px_rgb(5_43_38/0.35)] backdrop-blur-xl backdrop-saturate-150"
          : "border-b border-transparent bg-transparent",
      )}
      onMouseLeave={scheduleClose}
      onMouseEnter={cancelClose}
      onKeyDown={(e) => e.key === "Escape" && setOpenMenu(null)}
    >
      <a
        href="#main"
        className="sr-only focus:not-sr-only focus:absolute focus:left-4 focus:top-3 focus:z-50 focus:rounded-full focus:bg-white focus:px-4 focus:py-2 focus:text-ink"
      >
        Skip to content
      </a>
      <div className="mx-auto flex h-[4.5rem] w-full max-w-7xl items-center gap-6 px-5 sm:px-8">
        <Link href="/" aria-label="OmniConnect home" onClick={() => setOpenMenu(null)} className="shrink-0">
          <Logo dark={!solid} />
        </Link>

        <nav aria-label="Main" className="hidden flex-1 lg:block">
          <ul className="flex items-center gap-1">
            {navItems.map((item) => (
              <li key={item.label}>
                {item.columns ? (
                  <button
                    type="button"
                    aria-expanded={openMenu === item.label}
                    aria-controls="mega-panel"
                    onMouseEnter={() => {
                      cancelClose();
                      setOpenMenu(item.label);
                    }}
                    onClick={() => setOpenMenu((v) => (v === item.label ? null : item.label))}
                    className={cn(
                      "inline-flex items-center gap-1 rounded-full px-3.5 py-2 text-[0.95rem] font-medium transition-colors",
                      solid ? "text-ink/80 hover:bg-ink/5 hover:text-ink" : "text-white/85 hover:bg-white/10 hover:text-white",
                      openMenu === item.label && (solid ? "bg-ink/5 text-ink" : "bg-white/10 text-white"),
                    )}
                  >
                    {item.label}
                    <ChevronDown
                      aria-hidden
                      className={cn("size-4 transition-transform duration-200", openMenu === item.label && "rotate-180")}
                    />
                  </button>
                ) : (
                  <Link
                    href={item.href!}
                    onMouseEnter={() => setOpenMenu(null)}
                    className={cn(
                      "inline-flex rounded-full px-3.5 py-2 text-[0.95rem] font-medium transition-colors",
                      solid ? "text-ink/80 hover:bg-ink/5 hover:text-ink" : "text-white/85 hover:bg-white/10 hover:text-white",
                    )}
                  >
                    {item.label}
                  </Link>
                )}
              </li>
            ))}
          </ul>
        </nav>

        <div className="ml-auto hidden items-center gap-2 lg:flex">
          <Link
            href={site.app.login}
            className={cn(
              "rounded-full px-4 py-2 text-[0.95rem] font-medium transition-colors",
              solid ? "text-ink/80 hover:text-ink" : "text-white/85 hover:text-white",
            )}
          >
            Log in
          </Link>
          <Link href="/book-a-demo" className={buttonClass(solid ? "outline" : "outline-light", "sm")}>
            Book a demo
          </Link>
          <Link href={getSignupUrl({ ref: "header" })} className={buttonClass("primary", "sm")}>
            Start free trial
          </Link>
        </div>

        <button
          type="button"
          className={cn(
            "ml-auto inline-flex size-11 items-center justify-center rounded-full lg:hidden",
            solid ? "text-ink hover:bg-ink/5" : "text-white hover:bg-white/10",
          )}
          aria-label="Open menu"
          aria-expanded={mobileOpen}
          aria-controls="mobile-nav"
          onClick={() => setMobileOpen(true)}
        >
          <Menu className="size-6" />
        </button>
      </div>

      <AnimatePresence>
        {active?.columns && (
          <motion.div
            key={active.label}
            id="mega-panel"
            initial={{ opacity: 0, y: -8 }}
            animate={{ opacity: 1, y: 0 }}
            exit={{ opacity: 0, y: -6, transition: { duration: 0.15 } }}
            transition={{ duration: 0.28, ease }}
            className="absolute inset-x-0 top-full hidden lg:block"
          >
            <MegaPanel item={active} onNavigate={() => setOpenMenu(null)} />
          </motion.div>
        )}
      </AnimatePresence>

      <MobileNav open={mobileOpen} onClose={() => setMobileOpen(false)} />
    </header>
  );
}

function MegaPanel({ item, onNavigate }: { item: NavItem; onNavigate: () => void }) {
  const wide = item.columns!.length >= 4;
  return (
    <div className="mx-auto max-w-7xl px-5 sm:px-8">
      <div
        className={cn(
          "mt-2 grid rounded-[1.75rem] border border-line bg-white shadow-[0_30px_80px_-30px_rgb(5_43_38/0.45)]",
          wide ? "gap-0" : "gap-8 p-6 lg:grid-cols-[1fr_17rem]",
        )}
      >
        <div className={cn("grid", wide ? "grid-cols-4 gap-4 p-5" : item.columns!.length >= 3 ? "grid-cols-3 gap-6" : "grid-cols-2 gap-6")}>
          {item.columns!.map((col) => (
            <div key={col.heading}>
              <p className={cn("mb-2 px-3 text-sm font-semibold text-muted", wide && "mb-1")}>{col.heading}</p>
              <ul className="space-y-0.5">
                {col.links.map((link) => {
                  const Icon = link.icon;
                  return (
                    <li key={link.href}>
                      <Link
                        href={link.href}
                        onClick={onNavigate}
                        className={cn("group flex gap-3 rounded-2xl transition-colors hover:bg-brand-50", wide ? "p-2.5" : "p-3")}
                      >
                        {Icon && (
                          <span className="mt-0.5 flex size-9 shrink-0 items-center justify-center rounded-xl bg-brand-50 text-brand-600 transition-colors group-hover:bg-brand-500 group-hover:text-white">
                            <Icon className="size-[1.1rem]" aria-hidden />
                          </span>
                        )}
                        <span className="min-w-0">
                          <span className="block text-[0.95rem] font-semibold text-ink">{link.label}</span>
                          {link.description && <span className="mt-0.5 block text-sm leading-snug text-muted">{link.description}</span>}
                        </span>
                      </Link>
                    </li>
                  );
                })}
              </ul>
            </div>
          ))}
        </div>
        {wide && item.promo ? (
          <Link
            href={item.promo.href}
            onClick={onNavigate}
            className="lagoon group flex flex-wrap items-center gap-x-6 gap-y-1 rounded-b-[1.75rem] px-8 py-4"
          >
            <span className="font-display text-lg font-semibold">{item.promo.title}</span>
            <span className="text-sm text-white/75">{item.promo.body}</span>
            <span className="ml-auto text-sm font-semibold text-brand-300 underline-offset-4 group-hover:underline">{item.promo.cta}</span>
          </Link>
        ) : item.promo ? (
          <Link
            href={item.promo.href}
            onClick={onNavigate}
            className="lagoon bubble group flex flex-col justify-end p-6 transition-transform hover:-translate-y-0.5"
          >
            <span className="font-display text-xl font-semibold">{item.promo.title}</span>
            <span className="mt-2 text-sm leading-relaxed text-white/75">{item.promo.body}</span>
            <span className="mt-5 text-sm font-semibold text-brand-300 underline-offset-4 group-hover:underline">{item.promo.cta}</span>
          </Link>
        ) : (
          <div className="bubble flex flex-col justify-end bg-volt-100 p-6">
            <span className="font-display text-xl font-semibold text-ink">Questions about your setup?</span>
            <span className="mt-2 text-sm text-muted">Our team will walk you through it in 30 minutes.</span>
            <Link href="/book-a-demo" onClick={onNavigate} className="mt-5 text-sm font-semibold text-volt-600 underline-offset-4 hover:underline">
              Book a demo
            </Link>
          </div>
        )}
      </div>
    </div>
  );
}

function MobileNav({ open, onClose }: { open: boolean; onClose: () => void }) {
  const [expanded, setExpanded] = useState<string | null>("Product");
  const titleId = useId();
  return (
    <AnimatePresence>
      {open && (
        <div className="lg:hidden" key="mobile">
          <motion.div
            className="fixed inset-0 z-50 bg-lagoon-950/50 backdrop-blur-sm"
            initial={{ opacity: 0 }}
            animate={{ opacity: 1 }}
            exit={{ opacity: 0 }}
            onClick={onClose}
            aria-hidden
          />
          <motion.div
            id="mobile-nav"
            role="dialog"
            aria-modal="true"
            aria-labelledby={titleId}
            className="fixed inset-y-0 right-0 z-50 flex w-full max-w-sm flex-col bg-white shadow-2xl"
            initial={{ x: "100%" }}
            animate={{ x: 0 }}
            exit={{ x: "100%" }}
            transition={{ duration: 0.35, ease }}
          >
            <div className="flex h-[4.5rem] items-center justify-between border-b border-line px-5">
              <span id={titleId} className="sr-only">
                Menu
              </span>
              <Link href="/" onClick={onClose} aria-label="OmniConnect home">
                <Logo />
              </Link>
              <button type="button" onClick={onClose} aria-label="Close menu" className="inline-flex size-11 items-center justify-center rounded-full hover:bg-ink/5">
                <X className="size-6" />
              </button>
            </div>
            <nav aria-label="Mobile" className="flex-1 overflow-y-auto px-3 py-4">
              <ul>
                {navItems.map((item) => (
                  <li key={item.label} className="border-b border-line/70 last:border-0">
                    {item.columns ? (
                      <>
                        <button
                          type="button"
                          className="flex w-full items-center justify-between px-2 py-4 text-left text-lg font-semibold"
                          aria-expanded={expanded === item.label}
                          onClick={() => setExpanded((v) => (v === item.label ? null : item.label))}
                        >
                          {item.label}
                          <ChevronDown className={cn("size-5 transition-transform", expanded === item.label && "rotate-180")} aria-hidden />
                        </button>
                        <AnimatePresence initial={false}>
                          {expanded === item.label && (
                            <motion.div
                              initial={{ height: 0, opacity: 0 }}
                              animate={{ height: "auto", opacity: 1 }}
                              exit={{ height: 0, opacity: 0 }}
                              transition={{ duration: 0.25, ease }}
                              className="overflow-hidden"
                            >
                              {item.columns.map((col) => (
                                <div key={col.heading} className="pb-3">
                                  <p className="px-2 pb-1 text-sm font-semibold text-muted">{col.heading}</p>
                                  <ul>
                                    {col.links.map((link) => (
                                      <li key={link.href}>
                                        <Link href={link.href} onClick={onClose} className="block rounded-xl px-2 py-2.5 text-ink/85 hover:bg-brand-50">
                                          {link.label}
                                        </Link>
                                      </li>
                                    ))}
                                  </ul>
                                </div>
                              ))}
                              {item.promo && (
                                <Link href={item.promo.href} onClick={onClose} className="mb-3 block rounded-xl bg-brand-50 px-2 py-2.5 font-semibold text-brand-600">
                                  {item.promo.cta}
                                </Link>
                              )}
                            </motion.div>
                          )}
                        </AnimatePresence>
                      </>
                    ) : (
                      <Link href={item.href!} onClick={onClose} className="block px-2 py-4 text-lg font-semibold">
                        {item.label}
                      </Link>
                    )}
                  </li>
                ))}
                {companyLinks.map((link) => (
                  <li key={link.href} className="border-b border-line/70 last:border-0">
                    <Link href={link.href} onClick={onClose} className="block px-2 py-4 text-lg font-semibold">
                      {link.label}
                    </Link>
                  </li>
                ))}
              </ul>
            </nav>
            <div className="grid gap-2 border-t border-line p-5">
              <Link href={getSignupUrl({ ref: "mobile-nav" })} onClick={onClose} className={buttonClass("primary", "md")}>
                Start free trial
              </Link>
              <div className="grid grid-cols-2 gap-2">
                <Link href="/book-a-demo" onClick={onClose} className={buttonClass("outline", "md")}>
                  Book a demo
                </Link>
                <Link href={site.app.login} onClick={onClose} className={buttonClass("ghost", "md", "border border-line")}>
                  Log in
                </Link>
              </div>
            </div>
          </motion.div>
        </div>
      )}
    </AnimatePresence>
  );
}

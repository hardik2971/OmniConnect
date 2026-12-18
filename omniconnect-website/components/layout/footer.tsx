import Link from "next/link";
import { footerColumns, legalLinks } from "@/content/footer";
import { site } from "@/lib/site";
import { CookiePreferencesButton } from "@/components/consent/consent-manager";
import { Logo, LinkedinIcon, XIcon, YoutubeIcon, InstagramIcon } from "@/components/ui/icons";

const socials = [
  { label: "OmniConnect on LinkedIn", href: site.social.linkedin, Icon: LinkedinIcon },
  { label: "OmniConnect on X", href: site.social.x, Icon: XIcon },
  { label: "OmniConnect on YouTube", href: site.social.youtube, Icon: YoutubeIcon },
  { label: "OmniConnect on Instagram", href: site.social.instagram, Icon: InstagramIcon },
];

export function Footer() {
  return (
    <footer className="lagoon grain overflow-hidden">
      <div className="mx-auto max-w-7xl px-5 pt-20 pb-10 sm:px-8">
        <div className="grid gap-12 xl:grid-cols-[1fr_3.4fr]">
          <div className="max-w-sm">
            <Logo dark />
            <p className="mt-5 leading-relaxed text-white/70">
              The omnichannel conversation platform for teams who sell, support and grow on WhatsApp, Instagram, Messenger, Telegram, SMS, email and voice.
            </p>
            <p className="mt-6 text-sm text-white/60">
              Built on the official WhatsApp Cloud API
            </p>
            <ul className="mt-6 flex gap-2">
              {socials.map(({ label, href, Icon }) => (
                <li key={label}>
                  <a
                    href={href}
                    aria-label={label}
                    rel="noopener noreferrer"
                    target="_blank"
                    className="glass inline-flex size-10 items-center justify-center rounded-full text-white/80 transition-colors hover:text-white"
                  >
                    <Icon className="size-4" />
                  </a>
                </li>
              ))}
            </ul>
          </div>
          <div className="grid grid-cols-2 gap-10 sm:grid-cols-3 lg:grid-cols-5">
            {footerColumns.map((col) => (
              <nav key={col.heading} aria-label={col.heading}>
                <p className="font-display font-semibold text-white">{col.heading}</p>
                <ul className="mt-3">
                  {col.links.map((l) => (
                    <li key={l.href}>
                      <Link href={l.href} className="inline-flex min-h-10 items-center text-[0.95rem] text-white/65 transition-colors hover:text-brand-300">
                        {l.label}
                      </Link>
                    </li>
                  ))}
                </ul>
              </nav>
            ))}
          </div>
        </div>

        <p
          aria-hidden
          className="pointer-events-none mt-20 select-none font-display text-[clamp(3.5rem,15vw,13rem)] leading-[0.8] font-bold tracking-[-0.05em] text-white/[0.06]"
        >
          OmniConnect
        </p>

        <div className="mt-6 flex flex-col gap-4 border-t border-white/10 pt-6 text-sm text-white/55 sm:flex-row sm:items-center sm:justify-between">
          <p>
            © {site.lastUpdated.slice(0, 4)} {site.legalName}. WhatsApp is a trademark of Meta Platforms, Inc.
          </p>
          <ul className="flex flex-wrap gap-x-5">
            {legalLinks.map((l) => (
              <li key={l.href}>
                <Link href={l.href} className="inline-flex min-h-10 items-center hover:text-white">
                  {l.label}
                </Link>
              </li>
            ))}
            <li>
              <CookiePreferencesButton className="inline-flex min-h-10 cursor-pointer items-center hover:text-white" />
            </li>
          </ul>
        </div>
      </div>
    </footer>
  );
}

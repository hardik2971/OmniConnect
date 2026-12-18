import Link from "next/link";
import { channels } from "@/content/channels";
import { DoubleTick } from "@/components/ui/icons";

/** WhatsApp as the large lead tile, every other channel beside it. Server-rendered, no motion. */
export function ChannelHub() {
  const [whatsapp, ...rest] = channels;
  return (
    <ul className="grid grid-cols-2 gap-3 sm:grid-cols-4" aria-label="Channels you can connect">
      <li className="lagoon grain bubble col-span-2 flex flex-col justify-between p-7 sm:row-span-2">
        <span className="flex items-center gap-2 text-sm font-semibold text-brand-300">
          <span className="size-2.5 rounded-full" style={{ backgroundColor: whatsapp.color }} aria-hidden />
          Where most conversations start
        </span>
        <div className="mt-10">
          <p className="font-display text-4xl font-semibold tracking-tight sm:text-5xl">{whatsapp.name}</p>
          <ul className="mt-4 space-y-1.5 text-white/75">
            {["Official Cloud API", "Chats, calls and groups", "Templates, Flows and catalogue"].map((t) => (
              <li key={t} className="flex items-center gap-2">
                <DoubleTick className="h-2.5 w-4 shrink-0 text-tick" /> {t}
              </li>
            ))}
          </ul>
        </div>
      </li>
      {rest.map((c) => (
        <li key={c.key} className="bubble flex flex-col border border-line bg-white p-5">
          <span className="flex size-9 items-center justify-center rounded-xl text-sm font-semibold text-white" style={{ backgroundColor: c.color }} aria-hidden>
            {c.name[0]}
          </span>
          <p className="mt-4 font-display text-lg font-semibold">{c.name}</p>
          <p className="mt-1 text-sm leading-snug text-muted">{c.note}</p>
        </li>
      ))}
      <li className="col-span-2 sm:col-span-1">
        <Link
          href="/features/omnichannel-inbox"
          className="bubble flex h-full flex-col justify-end bg-brand-50 p-5 font-semibold text-brand-600 underline-offset-4 transition-colors hover:bg-brand-100 hover:underline"
        >
          <span className="text-sm font-normal text-muted">All of them in one inbox</span>
          <span className="mt-1">See the omnichannel inbox</span>
        </Link>
      </li>
    </ul>
  );
}

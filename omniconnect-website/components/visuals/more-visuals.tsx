import {
  Bot,
  CalendarDays,
  Check,
  CheckCircle2,
  Clock,
  Eye,
  Fingerprint,
  Heart,
  Image as ImageIcon,
  KeyRound,
  ListChecks,
  MapPin,
  MessageCircle,
  Mic,
  PauseCircle,
  PhoneForwarded,
  PhoneIncoming,
  Sparkles,
  Voicemail,
} from "lucide-react";
import { channels, getChannel } from "@/content/channels";
import { cn } from "@/lib/utils";
import { Frame } from "./frame";

/** A small coloured channel marker used inside the mock-ups. */
function ChannelChip({ channel, className }: { channel: string; className?: string }) {
  const c = getChannel(channel);
  return (
    <span className={cn("inline-flex items-center gap-1 rounded-full bg-paper px-2 py-0.5 text-[10px] font-semibold text-ink/75", className)}>
      <span className="size-1.5 rounded-full" style={{ backgroundColor: c.color }} aria-hidden />
      {c.short}
    </span>
  );
}

export function OmnichannelVisual() {
  const rows = [
    { name: "Aditi R.", msg: "Is the blue one back in stock?", channel: "instagram", owner: "Neha" },
    { name: "Karan M.", msg: "Send me the 3BHK floor plan", channel: "whatsapp", owner: "Rahul" },
    { name: "orders@example.com", msg: "Re: Invoice for order 2291", channel: "email", owner: "Asha" },
    { name: "Sana K.", msg: "Do you deliver to Indore?", channel: "messenger", owner: "Bot" },
    { name: "+91 98•••• 4410", msg: "Please call me back after 6", channel: "sms", owner: "Neha" },
  ];
  const tabs = ["All", "WhatsApp", "Instagram", "Messenger", "Email", "SMS"];
  return (
    <Frame title="Team inbox: every channel">
      <div className="flex gap-1.5 overflow-hidden border-b border-line px-4 py-2.5">
        {tabs.map((t, i) => (
          <span
            key={t}
            className={cn(
              "shrink-0 rounded-full px-2.5 py-1 text-[11px] font-semibold",
              i === 0 ? "bg-lagoon-900 text-white" : "bg-paper text-muted",
            )}
          >
            {t}
          </span>
        ))}
      </div>
      <ul className="divide-y divide-line">
        {rows.map((r, i) => (
          <li
            key={r.name}
            className="flex items-center gap-3 px-4 py-3 [animation:page-in_.6s_cubic-bezier(.22,1,.36,1)_both]"
            style={{ animationDelay: `${0.1 * i}s` }}
          >
            <span
              className="flex size-9 shrink-0 items-center justify-center rounded-full text-sm font-semibold text-white"
              style={{ backgroundColor: getChannel(r.channel).color }}
            >
              {r.name[0] === "+" ? "#" : r.name[0].toUpperCase()}
            </span>
            <div className="min-w-0 flex-1">
              <p className="flex items-center gap-2 text-sm font-semibold">
                <span className="truncate">{r.name}</span>
                <ChannelChip channel={r.channel} className="shrink-0" />
              </p>
              <p className="truncate text-xs text-muted">{r.msg}</p>
            </div>
            <span className="flex shrink-0 items-center gap-1 text-[11px] font-semibold">
              {r.owner === "Bot" ? <Bot className="size-3 text-volt-500" aria-hidden /> : <span className="size-1.5 rounded-full bg-brand-500" aria-hidden />}
              {r.owner}
            </span>
          </li>
        ))}
      </ul>
    </Frame>
  );
}

export function CopilotVisual() {
  return (
    <Frame title="Copilot">
      <div className="space-y-3 p-4 text-[13px] leading-snug">
        <div className="bubble-r ml-auto max-w-[80%] bg-bubble-out px-3.5 py-2">Which open chats are about refunds? Give them to Neha.</div>
        <div className="bubble max-w-[90%] bg-volt-100 px-3.5 py-2.5">
          <span className="mb-1 flex items-center gap-1 text-[10px] font-semibold text-volt-600">
            <Sparkles className="size-3" aria-hidden /> Copilot
          </span>
          6 open chats are tagged refund. I can assign them to Neha. Nothing changes until you confirm.
        </div>
        <div className="rounded-2xl border border-line bg-white p-3.5 shadow-[0_10px_30px_-20px_rgb(5_43_38/0.5)]">
          <p className="flex items-center gap-1.5 text-xs font-semibold text-muted">
            <ListChecks className="size-3.5 text-volt-500" aria-hidden /> Suggested change
          </p>
          <p className="mt-1.5 font-semibold">Assign 6 chats to Neha</p>
          <ul className="mt-1.5 space-y-0.5 text-xs text-muted">
            <li>Tag: refund, status: open</li>
            <li>Neha has access to these channels</li>
          </ul>
          <div className="mt-3 flex gap-2">
            <span className="flex-1 rounded-lg bg-brand-500 py-1.5 text-center text-xs font-semibold text-white">Confirm</span>
            <span className="flex-1 rounded-lg border border-line py-1.5 text-center text-xs font-semibold text-muted">Cancel</span>
          </div>
        </div>
        <p className="flex items-center justify-center gap-1.5 text-[11px] text-muted">
          <KeyRound className="size-3" aria-hidden /> Running on your own Claude key
        </p>
      </div>
    </Frame>
  );
}

export function CommentDmVisual() {
  return (
    <div className="grid gap-4 sm:grid-cols-2">
      <Frame title="Instagram post">
        <div className="p-3 text-[13px]">
          <div className="flex h-28 items-end rounded-xl bg-gradient-to-br from-[#f6c58f] via-[#d62976] to-volt-500 p-3">
            <span className="rounded-full bg-white/90 px-2 py-0.5 text-[10px] font-semibold">New drop: linen kurtas</span>
          </div>
          <div className="mt-3 space-y-2.5">
            <div>
              <p>
                <span className="font-semibold">meera.j</span> price?
              </p>
              <p className="mt-0.5 flex items-center gap-2 text-[11px] text-muted">
                <Heart className="size-3 fill-[#d62976] text-[#d62976]" aria-hidden /> Liked by you
              </p>
            </div>
            <div className="ml-4 border-l-2 border-line pl-3">
              <p>
                <span className="font-semibold">yourbrand</span> Sent you a DM with the details!
              </p>
            </div>
          </div>
        </div>
      </Frame>
      <Frame title="Direct message">
        <div className="space-y-2.5 bg-paper p-3 text-[13px] leading-snug">
          <div className="bubble-r ml-auto max-w-[90%] bg-volt-100 px-3 py-2">
            Hi Meera! The linen kurta is ₹2,490. Want me to check your size?
          </div>
          <div className="bubble max-w-[60%] bg-white px-3 py-2 shadow-sm">Yes, M please</div>
          <p className="mx-auto flex w-fit items-center gap-1 rounded-full bg-white px-2.5 py-1 text-[10px] font-semibold text-volt-600">
            <Bot className="size-3" aria-hidden /> AI agent took over
          </p>
        </div>
      </Frame>
    </div>
  );
}

export function AdsVisual() {
  const goals = ["Click to WhatsApp", "Leads", "Traffic", "Sales"];
  return (
    <Frame title="New ad campaign">
      <div className="space-y-4 p-4 text-[13px]">
        <div>
          <p className="text-xs font-semibold text-muted">Goal</p>
          <div className="mt-1.5 flex flex-wrap gap-1.5">
            {goals.map((g, i) => (
              <span key={g} className={cn("rounded-full px-2.5 py-1 text-[11px] font-semibold", i === 0 ? "bg-brand-500 text-white" : "bg-paper text-muted")}>
                {g}
              </span>
            ))}
          </div>
        </div>
        <dl className="space-y-2">
          {[
            { icon: MapPin, k: "Places", v: "Mumbai + 25 km, Pune, Gujarat" },
            { icon: Heart, k: "Interests", v: "Yoga, Handloom, Home décor" },
            { icon: ImageIcon, k: "Placements", v: "Feeds, Stories, Reels, WhatsApp Status" },
          ].map((r) => (
            <div key={r.k} className="flex items-start gap-2.5 rounded-xl border border-line px-3 py-2">
              <r.icon className="mt-0.5 size-3.5 shrink-0 text-brand-600" aria-hidden />
              <dt className="w-20 shrink-0 text-xs font-semibold text-muted">{r.k}</dt>
              <dd className="text-xs font-medium">{r.v}</dd>
            </div>
          ))}
        </dl>
        <div className="flex items-center justify-between rounded-xl bg-brand-50 px-3 py-2.5 text-xs">
          <span className="font-semibold text-brand-600">Estimate shown from Meta</span>
          <span className="flex items-center gap-1 font-semibold text-muted">
            <PauseCircle className="size-3.5" aria-hidden /> Created paused
          </span>
        </div>
      </div>
    </Frame>
  );
}

export function VoiceVisual() {
  return (
    <Frame title="Voice flow: Main line">
      <div className="p-4 text-[13px]">
        <div className="flex items-center gap-2.5 rounded-2xl bg-lagoon-900 p-3 text-white">
          <PhoneIncoming className="size-4 text-brand-300" aria-hidden />
          <span className="font-semibold">Incoming call</span>
          <span className="ml-auto text-[11px] text-white/60">Twilio number</span>
        </div>
        <div className="ml-5 h-4 w-px bg-line" aria-hidden />
        <div className="rounded-2xl border border-line p-3">
          <p className="flex items-center gap-1.5 text-xs font-semibold text-muted">
            <Mic className="size-3.5 text-brand-600" aria-hidden /> Menu
          </p>
          <p className="mt-1">&ldquo;Press 1 for sales, 2 for support.&rdquo;</p>
        </div>
        <div className="mt-3 grid grid-cols-3 gap-2 text-[11px]">
          {[
            { key: "1", label: "Transfer to sales", icon: PhoneForwarded, tone: "bg-brand-50 text-brand-600" },
            { key: "2", label: "AI voice bot", icon: Bot, tone: "bg-volt-100 text-volt-600" },
            { key: "Closed", label: "Take a voicemail", icon: Voicemail, tone: "bg-paper text-muted" },
          ].map((b, i) => (
            <div
              key={b.key}
              className="rounded-xl border border-line p-2.5 [animation:page-in_.6s_cubic-bezier(.22,1,.36,1)_both]"
              style={{ animationDelay: `${0.15 + i * 0.12}s` }}
            >
              <span className={cn("inline-flex rounded-md px-1.5 py-0.5 font-semibold", b.tone)}>{b.key}</span>
              <p className="mt-1.5 flex items-start gap-1 font-semibold leading-tight">
                <b.icon className="mt-px size-3 shrink-0" aria-hidden /> {b.label}
              </p>
            </div>
          ))}
        </div>
        <p className="mt-4 flex items-center justify-between rounded-xl bg-paper px-3 py-2 text-[11px] text-muted">
          <span>Recording on</span>
          <span>Sample flow</span>
        </p>
      </div>
    </Frame>
  );
}

export function CrmVisual() {
  const cols = [
    { stage: "New lead", deals: [{ n: "Ananya, 2BHK", v: "₹78L" }, { n: "Ravi, Villa", v: "₹2.1Cr" }] },
    { stage: "Site visit", deals: [{ n: "Farah, 3BHK", v: "₹1.2Cr" }] },
    { stage: "Negotiation", deals: [{ n: "Imran, 3BHK", v: "₹1.05Cr" }] },
  ];
  return (
    <Frame title="Pipeline: Residential sales">
      <div className="grid grid-cols-3 gap-2 bg-paper p-3">
        {cols.map((c, ci) => (
          <div key={c.stage}>
            <p className="px-1 pb-2 text-[11px] font-semibold text-muted">{c.stage}</p>
            <div className="space-y-2">
              {c.deals.map((d, i) => (
                <div
                  key={d.n}
                  className="rounded-xl border border-line bg-white p-2 [animation:page-in_.6s_cubic-bezier(.22,1,.36,1)_both]"
                  style={{ animationDelay: `${0.1 * (ci + i)}s` }}
                >
                  <p className="text-[11px] leading-tight font-semibold">{d.n}</p>
                  <p className="mt-1 text-[11px] text-muted">{d.v}</p>
                  <MessageCircle className="mt-1 size-3 text-brand-500" aria-label="Has a chat" />
                </div>
              ))}
            </div>
          </div>
        ))}
      </div>
      <div className="flex flex-wrap items-center gap-2 border-t border-line px-4 py-3 text-[11px]">
        {["HubSpot", "Salesforce", "Zoho CRM"].map((c) => (
          <span key={c} className="flex items-center gap-1 rounded-full bg-brand-50 px-2 py-0.5 font-semibold text-brand-600">
            <Check className="size-3" aria-hidden /> {c}
          </span>
        ))}
        <span className="ml-auto text-muted">Sample data</span>
      </div>
    </Frame>
  );
}

export function EmailVisual() {
  return (
    <Frame title="Email template: Festive offer">
      <div className="bg-paper p-4">
        <div className="mx-auto max-w-xs overflow-hidden rounded-xl bg-white text-[12px] shadow-sm">
          <p className="border-b border-line px-4 py-2 text-[11px] text-muted">
            Subject: <span className="font-semibold text-ink">{"{{first_name}}"}, your festive picks are here</span>
          </p>
          <div className="space-y-2.5 p-4">
            <p className="font-display text-base font-semibold">Hi Priya, the festive edit is live</p>
            <div className="h-16 rounded-lg bg-gradient-to-br from-brand-300 via-brand-500 to-lagoon-700" />
            <p className="text-muted">Your favourites from last season are back. Reply to this email or message us on WhatsApp.</p>
            <span className="inline-block rounded-lg bg-lagoon-900 px-3 py-1.5 text-[11px] font-semibold text-white">Shop the edit</span>
            <p className="border-t border-line pt-2 text-[10px] text-muted">
              You get this because you shop with us. <span className="underline">Unsubscribe</span>
            </p>
          </div>
        </div>
        <div className="mt-3 flex flex-wrap justify-center gap-1.5 text-[10px] font-semibold text-muted">
          {["Title", "Text", "Image", "Button", "Divider", "Footer"].map((b) => (
            <span key={b} className="rounded-md border border-line bg-white px-2 py-0.5">
              {b}
            </span>
          ))}
        </div>
      </div>
    </Frame>
  );
}

export function BookingsVisual() {
  const days = ["Mon", "Tue", "Wed", "Thu", "Fri"];
  const slots = ["10:00", "11:00", "12:00", "15:00"];
  const busy = new Set(["Tue-11:00", "Thu-15:00", "Mon-12:00"]);
  return (
    <Frame title="Booking link: 30-minute consultation">
      <div className="p-4">
        <div className="grid grid-cols-5 gap-1.5 text-center text-[11px]">
          {days.map((d) => (
            <p key={d} className="pb-1 font-semibold text-muted">
              {d}
            </p>
          ))}
          {slots.flatMap((s) =>
            days.map((d) => {
              const id = `${d}-${s}`;
              const chosen = id === "Wed-11:00";
              return (
                <span
                  key={id}
                  className={cn(
                    "rounded-lg py-1.5 font-semibold",
                    chosen ? "bg-brand-500 text-white" : busy.has(id) ? "bg-paper text-muted/50 line-through" : "border border-brand-100 text-brand-600",
                  )}
                >
                  {s}
                </span>
              );
            }),
          )}
        </div>
        <div className="mt-4 flex items-center gap-3 rounded-2xl bg-brand-50 p-3 text-xs">
          <CalendarDays className="size-5 shrink-0 text-brand-600" aria-hidden />
          <div>
            <p className="font-semibold">Wed 11:00 with Dr. Mehta</p>
            <p className="text-muted">Added to her Google Calendar</p>
          </div>
          <CheckCircle2 className="ml-auto size-4 text-brand-600" aria-hidden />
        </div>
        <p className="mt-2 flex items-center gap-1 text-[11px] text-muted">
          <Clock className="size-3" aria-hidden /> Busy times from Google Calendar are crossed out
        </p>
      </div>
    </Frame>
  );
}

export function SecurityVisual() {
  const people = [
    { name: "Neha", role: "Operator", ch: ["whatsapp", "instagram"] },
    { name: "Rahul", role: "Broadcast manager", ch: ["whatsapp", "email", "sms"] },
    { name: "Asha", role: "Administrator", ch: channels.slice(0, 3).map((c) => c.key) },
  ];
  return (
    <Frame title="Team and access">
      <ul className="divide-y divide-line">
        {people.map((p) => (
          <li key={p.name} className="flex items-center gap-3 px-4 py-3">
            <span className="flex size-9 shrink-0 items-center justify-center rounded-full bg-brand-100 text-sm font-semibold text-brand-600">{p.name[0]}</span>
            <div className="min-w-0 flex-1">
              <p className="text-sm font-semibold">{p.name}</p>
              <p className="text-xs text-muted">{p.role}</p>
            </div>
            <div className="flex flex-wrap justify-end gap-1">
              {p.role === "Administrator" ? (
                <span className="rounded-full bg-paper px-2 py-0.5 text-[10px] font-semibold text-muted">All channels</span>
              ) : (
                p.ch.map((c) => <ChannelChip key={c} channel={c} />)
              )}
            </div>
          </li>
        ))}
      </ul>
      <div className="grid grid-cols-2 gap-2 border-t border-line bg-paper/60 p-3 text-[11px]">
        <p className="flex items-center gap-1.5 rounded-xl bg-white px-2.5 py-2 font-semibold">
          <Eye className="size-3.5 text-brand-600" aria-hidden /> +91 98•••• ••210
        </p>
        <p className="flex items-center gap-1.5 rounded-xl bg-white px-2.5 py-2 font-semibold">
          <Fingerprint className="size-3.5 text-brand-600" aria-hidden /> 2-step sign-in on
        </p>
      </div>
    </Frame>
  );
}

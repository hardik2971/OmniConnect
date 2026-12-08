import {
  Bot,
  CheckCircle2,
  Clock,
  CreditCard,
  FileText,
  Heart,
  Mic,
  MousePointerClick,
  Phone,
  PhoneOff,
  Send,
  ShoppingBag,
  Tag,
  Timer,
  UserCheck,
  Zap,
} from "lucide-react";
import type { FeatureVisual } from "@/content/features";
import { InstagramIcon } from "@/components/ui/icons";
import { FlowBuilder } from "./flow-builder";
import { cn } from "@/lib/utils";

/** Device-ish frame shared by the mock UIs. */
function Frame({ children, className, title }: { children: React.ReactNode; className?: string; title?: string }) {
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

function InboxVisual() {
  const rows = [
    { name: "Aditi R.", msg: "Can I change my delivery address?", owner: "Neha", sla: "1m left", tag: "Support", hot: true },
    { name: "Karan M.", msg: "Send me the 3BHK floor plan", owner: "Rahul", sla: "4m left", tag: "Hot lead" },
    { name: "Sana (Instagram)", msg: "Is the sale still on?", owner: "Bot", sla: "Answered", tag: "Instagram" },
    { name: "Dev P.", msg: "Payment done, please confirm", owner: "Neha", sla: "Answered", tag: "Billing" },
  ];
  return (
    <Frame title="Team inbox: Support + Sales">
      <ul className="divide-y divide-line">
        {rows.map((r) => (
          <li key={r.name} className="flex items-center gap-3 px-4 py-3">
            <span className="flex size-9 shrink-0 items-center justify-center rounded-full bg-brand-100 text-sm font-semibold text-brand-600">{r.name[0]}</span>
            <div className="min-w-0 flex-1">
              <p className="flex items-center gap-2 text-sm font-semibold">
                {r.name}
                <span className="rounded-full bg-paper px-2 py-0.5 text-[10px] font-semibold text-muted">{r.tag}</span>
              </p>
              <p className="truncate text-xs text-muted">{r.msg}</p>
            </div>
            <div className="text-right">
              <p className="flex items-center justify-end gap-1 text-[11px] font-semibold">
                {r.owner === "Bot" ? <Bot className="size-3 text-volt-500" aria-hidden /> : <UserCheck className="size-3 text-brand-500" aria-hidden />}
                {r.owner}
              </p>
              <p className={cn("mt-0.5 flex items-center justify-end gap-1 text-[11px]", r.hot ? "font-semibold text-[#d9480f]" : "text-muted")}>
                <Timer className="size-3" aria-hidden /> {r.sla}
              </p>
            </div>
          </li>
        ))}
      </ul>
      <div className="flex items-center gap-2 border-t border-line bg-paper/60 px-4 py-3 text-xs text-muted">
        <span className="rounded-lg bg-volt-100 px-2 py-1 font-semibold text-volt-600">Private note</span>
        @Rahul this customer is a repeat buyer, offer the loyalty discount.
      </div>
    </Frame>
  );
}

function CampaignVisual() {
  const bars = [
    { label: "Delivered", value: 98 },
    { label: "Read", value: 94 },
    { label: "Clicked", value: 38 },
    { label: "Ordered", value: 12 },
  ];
  return (
    <div className="grid gap-4 sm:grid-cols-[1fr_1.1fr]">
      <Frame>
        <div className="bg-[#efeae2] p-3">
          <div className="bubble overflow-hidden bg-white shadow-sm">
            <div className="h-28 bg-gradient-to-br from-brand-400 via-brand-500 to-lagoon-700" />
            <div className="p-3 text-[13px] leading-snug">
              <p className="font-semibold">Hi Priya, the Diwali edit is live</p>
              <p className="mt-1 text-muted">Your favourites from last season are back, with 20% off until Sunday.</p>
            </div>
            <div className="grid border-t border-line text-center text-[12px] font-semibold text-tick">
              <span className="py-2">Shop the edit</span>
              <span className="border-t border-line py-2">Remind me later</span>
            </div>
          </div>
        </div>
      </Frame>
      <Frame title="Campaign: Diwali edit">
        <div className="space-y-3 p-4">
          {bars.map((b, i) => (
            <div key={b.label}>
              <div className="flex justify-between text-xs">
                <span className="font-medium">{b.label}</span>
                <span className="font-semibold">{b.value}%</span>
              </div>
              <div className="mt-1 h-2 overflow-hidden rounded-full bg-paper">
                <div
                  className="h-full origin-left rounded-full bg-brand-500 [animation:grow_1.2s_cubic-bezier(.22,1,.36,1)_both]"
                  style={{ width: `${b.value}%`, animationDelay: `${0.2 + i * 0.15}s` }}
                />
              </div>
            </div>
          ))}
          <div className="mt-4 rounded-2xl bg-brand-50 p-3">
            <p className="text-xs text-muted">Attributed revenue</p>
            <p className="font-display text-2xl font-semibold">₹4,82,300</p>
          </div>
        </div>
      </Frame>
    </div>
  );
}

function AiAgentVisual() {
  return (
    <Frame title="AI agent preview">
      <div className="space-y-2.5 bg-[#efeae2] p-4 text-[13px] leading-snug">
        <div className="bubble max-w-[80%] bg-white px-3.5 py-2 shadow-sm">Kya aap Pune mein same-day delivery karte ho?</div>
        <div className="bubble-r ml-auto max-w-[85%] bg-volt-100 px-3.5 py-2">
          <span className="mb-0.5 flex items-center gap-1 text-[10px] font-semibold text-volt-600">
            <Bot className="size-3" aria-hidden /> OmniConnect AI
          </span>
          Haan! Pune mein 2 baje tak order karne par same-day delivery milti hai. Aapka pincode bata dijiye, main check kar deta hoon.
          <span className="mt-2 flex items-center gap-1 text-[10px] text-volt-600">
            <FileText className="size-3" aria-hidden /> Source: Shipping policy, section 2
          </span>
        </div>
        <div className="bubble max-w-[60%] bg-white px-3.5 py-2 shadow-sm">411014</div>
        <div className="bubble-r ml-auto max-w-[85%] bg-volt-100 px-3.5 py-2">
          411014 eligible hai. Abhi order karein to aaj shaam 7 baje tak pahunch jayega.
        </div>
        <div className="mx-auto w-fit rounded-full bg-white/90 px-3 py-1 text-[11px] font-semibold text-muted">
          Confidence 0.94. No handoff needed
        </div>
      </div>
    </Frame>
  );
}

function ApiVisual() {
  return (
    <div className="overflow-hidden rounded-[1.75rem] border border-white/10 bg-lagoon-950 font-mono text-[12.5px] leading-relaxed text-white/85 shadow-[0_40px_100px_-40px_rgb(0_0_0/0.8)]">
      <div className="flex items-center justify-between border-b border-white/10 px-4 py-2.5 text-xs text-white/50">
        <span>POST /v1/messages</span>
        <span className="rounded-full bg-brand-500/20 px-2 py-0.5 text-brand-300">200 OK in 84ms</span>
      </div>
      <pre className="overflow-x-auto p-4">
        <code>
          <span className="text-brand-300">curl</span> https://api.omniconnect.example/v1/messages \{"\n"}
          {"  "}-H <span className="text-[#f9d97b]">&quot;Authorization: Bearer $OC_KEY&quot;</span> \{"\n"}
          {"  "}-d <span className="text-[#f9d97b]">&apos;{"{"}</span>{"\n"}
          {"    "}<span className="text-volt-400">&quot;to&quot;</span>: <span className="text-[#f9d97b]">&quot;+919800000000&quot;</span>,{"\n"}
          {"    "}<span className="text-volt-400">&quot;template&quot;</span>: <span className="text-[#f9d97b]">&quot;order_shipped&quot;</span>,{"\n"}
          {"    "}<span className="text-volt-400">&quot;variables&quot;</span>: [<span className="text-[#f9d97b]">&quot;Priya&quot;</span>, <span className="text-[#f9d97b]">&quot;#OC-2291&quot;</span>]{"\n"}
          {"  "}<span className="text-[#f9d97b]">{"}"}&apos;</span>
        </code>
      </pre>
      <div className="border-t border-white/10 bg-white/[0.03] p-4">
        <p className="mb-1 text-xs text-white/40">Webhook: message.status</p>
        <code className="block">
          {"{ "}<span className="text-volt-400">&quot;id&quot;</span>: <span className="text-[#f9d97b]">&quot;msg_8Hq2&quot;</span>, <span className="text-volt-400">&quot;status&quot;</span>:{" "}
          <span className="text-brand-300">&quot;read&quot;</span>
          {" }"}
        </code>
      </div>
    </div>
  );
}

function CallingVisual() {
  return (
    <div className="relative mx-auto max-w-sm">
      <Frame>
        <div className="lagoon flex flex-col items-center px-6 pt-10 pb-8 text-center">
          <div className="relative">
            <span className="absolute inset-0 animate-pulse-ring rounded-full bg-brand-400/50" />
            <span className="absolute inset-0 animate-pulse-ring rounded-full bg-brand-400/40 [animation-delay:0.8s]" />
            <span className="relative flex size-20 items-center justify-center rounded-full bg-brand-500 font-display text-3xl font-semibold">A</span>
          </div>
          <p className="mt-6 font-display text-xl font-semibold">Ankit Verma</p>
          <p className="text-sm text-white/65">WhatsApp voice call to the Sales queue</p>
          <div className="mt-5 w-full rounded-2xl bg-white/10 p-3 text-left text-xs text-white/80">
            <p className="font-semibold text-white">Context</p>
            <p className="mt-1">Asked about the Pro plan yesterday. Owner: you. Deal stage: demo done.</p>
          </div>
          <div className="mt-7 flex gap-8">
            <span className="flex size-14 items-center justify-center rounded-full bg-[#e5484d]" aria-hidden>
              <PhoneOff className="size-6" />
            </span>
            <span className="flex size-14 items-center justify-center rounded-full bg-brand-500" aria-hidden>
              <Phone className="size-6" />
            </span>
          </div>
        </div>
      </Frame>
      <div className="absolute -right-6 bottom-10 hidden items-center gap-2 rounded-2xl bg-white px-3 py-2 text-xs font-semibold text-ink shadow-xl sm:flex">
        <Mic className="size-4 text-brand-500" aria-hidden /> Recording on
      </div>
    </div>
  );
}

function CtwaVisual() {
  return (
    <div className="grid items-center gap-4 sm:grid-cols-[1fr_auto_1fr]">
      <Frame>
        <div className="p-3">
          <div className="flex items-center gap-2 text-xs">
            <span className="size-7 rounded-full bg-gradient-to-br from-brand-400 to-volt-500" />
            <span className="font-semibold">Northwind Realty</span>
            <span className="text-muted">Sponsored</span>
          </div>
          <div className="mt-2 h-32 rounded-xl bg-gradient-to-br from-lagoon-700 via-brand-600 to-brand-400" />
          <p className="mt-2 text-[13px] font-semibold">3BHK homes from ₹1.2 Cr, 10 min from the metro</p>
          <span className="mt-2 flex items-center justify-center gap-1.5 rounded-lg bg-brand-500 py-2 text-xs font-semibold text-white">
            <MousePointerClick className="size-3.5" aria-hidden /> Send WhatsApp message
          </span>
        </div>
      </Frame>
      <div className="mx-auto flex size-10 items-center justify-center rounded-full bg-white/10 text-brand-300 sm:rotate-0" aria-hidden>
        <Send className="size-4" />
      </div>
      <Frame>
        <div className="space-y-2 bg-[#efeae2] p-3 text-[13px] leading-snug">
          <div className="bubble max-w-[85%] bg-white px-3 py-2 shadow-sm">Hi, I&apos;m interested in the 3BHK.</div>
          <div className="bubble-r ml-auto max-w-[90%] bg-volt-100 px-3 py-2">Great choice! What is your budget?</div>
          <div className="grid grid-cols-2 gap-1 text-center text-[12px] font-semibold text-tick">
            <span className="rounded-xl bg-white py-1.5">Under ₹1.5 Cr</span>
            <span className="rounded-xl bg-white py-1.5">₹1.5 Cr+</span>
          </div>
          <div className="mx-auto w-fit rounded-full bg-brand-500 px-3 py-1 text-[11px] font-semibold text-white">Qualified and routed to Rahul</div>
        </div>
      </Frame>
    </div>
  );
}

function InstagramVisual() {
  return (
    <div className="grid gap-4 sm:grid-cols-2">
      <Frame>
        <div className="aspect-[4/3] bg-gradient-to-br from-[#feda75] via-[#d62976] to-[#4f5bd5]" />
        <div className="space-y-2 p-3 text-[13px]">
          <p className="flex items-center gap-1.5">
            <Heart className="size-4 text-[#d62976]" aria-hidden /> <span className="font-semibold">2,184 likes</span>
          </p>
          <p>
            <span className="font-semibold">riya.styles</span> LINK please!
          </p>
          <p className="rounded-xl bg-paper px-2.5 py-1.5 text-xs">
            <span className="font-semibold">kesarandco</span> Sent it to your DMs, Riya!
            <span className="ml-1 text-[10px] text-volt-600">auto-reply</span>
          </p>
        </div>
      </Frame>
      <Frame title="Instagram DM">
        <div className="space-y-2 p-3 text-[13px] leading-snug">
          <div className="bubble-r ml-auto max-w-[90%] bg-gradient-to-br from-volt-500 to-[#d62976] px-3 py-2 text-white">
            Here&apos;s the link to the saffron gift box. Want 10% off? Share your WhatsApp number.
          </div>
          <div className="bubble max-w-[60%] bg-paper px-3 py-2">+91 98xxx xxx21</div>
          <div className="bubble-r ml-auto max-w-[90%] bg-gradient-to-br from-volt-500 to-[#d62976] px-3 py-2 text-white">
            Done! Your code is on WhatsApp now.
          </div>
          <p className="flex items-center justify-center gap-1.5 pt-1 text-[11px] font-semibold text-brand-600">
            <InstagramIcon className="size-3.5" /> Lead saved and moved to WhatsApp
          </p>
        </div>
      </Frame>
    </div>
  );
}

function AutomationVisual() {
  const steps = [
    { icon: ShoppingBag, title: "Shopify: checkout abandoned", meta: "Trigger" },
    { icon: Clock, title: "Wait 30 minutes", meta: "Delay" },
    { icon: Zap, title: "Has the order been paid?", meta: "Condition" },
    { icon: Send, title: "Send template: cart_reminder", meta: "WhatsApp" },
    { icon: Tag, title: "Tag contact: cart-recovered", meta: "Action" },
  ];
  return (
    <Frame title="Workflow: Cart recovery">
      <ol className="relative space-y-3 p-5">
        <span className="absolute left-[2.4rem] top-8 bottom-8 w-px bg-line" aria-hidden />
        {steps.map((s, i) => (
          <li
            key={s.title}
            className="relative flex items-center gap-3 rounded-2xl border border-line bg-white p-3 [animation:page-in_.6s_cubic-bezier(.22,1,.36,1)_both]"
            style={{ animationDelay: `${0.15 * i}s` }}
          >
            <span className={cn("flex size-9 items-center justify-center rounded-xl", i === 3 ? "bg-brand-500 text-white" : "bg-brand-50 text-brand-600")}>
              <s.icon className="size-4" aria-hidden />
            </span>
            <span className="flex-1 text-sm font-semibold">{s.title}</span>
            <span className="text-[11px] text-muted">{s.meta}</span>
          </li>
        ))}
      </ol>
      <div className="flex items-center justify-between border-t border-line bg-brand-50 px-5 py-3 text-xs">
        <span className="font-semibold text-brand-600">1,204 runs this week</span>
        <span className="text-muted">18.6% recovered</span>
      </div>
    </Frame>
  );
}

function CommerceVisual() {
  return (
    <Frame>
      <div className="space-y-2.5 bg-[#efeae2] p-4 text-[13px]">
        <div className="grid grid-cols-3 gap-2">
          {["from-[#f6c58f] to-[#d9480f]", "from-brand-300 to-brand-600", "from-volt-400 to-volt-600"].map((g, i) => (
            <div key={g} className="overflow-hidden rounded-xl bg-white shadow-sm">
              <div className={cn("h-16 bg-gradient-to-br", g)} />
              <p className="px-2 pt-1.5 text-[11px] font-semibold">{["Saffron box", "Green tea", "Lavender oil"][i]}</p>
              <p className="px-2 pb-2 text-[11px] text-muted">{["₹1,299", "₹449", "₹699"][i]}</p>
            </div>
          ))}
        </div>
        <div className="bubble ml-auto max-w-[85%] bg-white p-3 shadow-sm">
          <p className="flex items-center gap-1.5 font-semibold">
            <ShoppingBag className="size-4 text-brand-500" aria-hidden /> Cart: 2 items
          </p>
          <p className="mt-1 text-muted">Saffron box, Green tea</p>
          <p className="mt-2 flex justify-between border-t border-line pt-2 font-semibold">
            Total <span>₹1,748</span>
          </p>
          <span className="mt-2 flex items-center justify-center gap-1.5 rounded-lg bg-brand-500 py-2 text-xs font-semibold text-white">
            <CreditCard className="size-3.5" aria-hidden /> Pay via UPI
          </span>
        </div>
        <p className="mx-auto flex w-fit items-center gap-1.5 rounded-full bg-white/90 px-3 py-1 text-[11px] font-semibold text-brand-600">
          <CheckCircle2 className="size-3.5" aria-hidden /> Payment received via Razorpay
        </p>
      </div>
    </Frame>
  );
}

function AnalyticsVisual() {
  const data = [42, 55, 48, 66, 72, 61, 84, 78, 92, 88, 96, 104];
  const max = Math.max(...data);
  return (
    <Frame title="Revenue from WhatsApp, last 12 weeks">
      <div className="p-5">
        <div className="flex items-baseline justify-between">
          <p className="font-display text-3xl font-semibold">₹18.4L</p>
          <p className="rounded-full bg-brand-50 px-2 py-0.5 text-xs font-semibold text-brand-600">+38% vs last quarter</p>
        </div>
        <div className="mt-5 flex h-40 items-end gap-1.5">
          {data.map((v, i) => (
            <div
              key={i}
              className="flex-1 origin-bottom rounded-t-md bg-brand-500/85 [animation:rise_1s_cubic-bezier(.22,1,.36,1)_both] last:bg-volt-500"
              style={{ height: `${(v / max) * 100}%`, animationDelay: `${i * 0.05}s` }}
            />
          ))}
        </div>
        <div className="mt-4 grid grid-cols-3 gap-2 text-center text-xs">
          {[
            ["2m 10s", "First response"],
            ["68%", "Bot resolved"],
            ["4.8", "CSAT"],
          ].map(([v, l]) => (
            <div key={l} className="rounded-xl bg-paper py-2">
              <p className="font-display text-base font-semibold">{v}</p>
              <p className="text-muted">{l}</p>
            </div>
          ))}
        </div>
      </div>
    </Frame>
  );
}

export function FeatureVisualView({ visual }: { visual: FeatureVisual }) {
  switch (visual) {
    case "inbox":
      return <InboxVisual />;
    case "campaign":
      return <CampaignVisual />;
    case "ai-agent":
      return <AiAgentVisual />;
    case "flow":
      return <FlowBuilder />;
    case "api":
      return <ApiVisual />;
    case "calling":
      return <CallingVisual />;
    case "ctwa":
      return <CtwaVisual />;
    case "instagram":
      return <InstagramVisual />;
    case "automation":
      return <AutomationVisual />;
    case "commerce":
      return <CommerceVisual />;
    case "analytics":
      return <AnalyticsVisual />;
  }
}


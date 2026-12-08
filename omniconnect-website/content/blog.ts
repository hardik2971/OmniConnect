/** Blog content. Typed blocks keep posts portable to a CMS later. */

export type BlogBlock =
  | { t: "h2"; text: string }
  | { t: "h3"; text: string }
  | { t: "p"; text: string }
  | { t: "ul"; items: string[] }
  | { t: "ol"; items: string[] }
  | { t: "quote"; text: string }
  | { t: "callout"; text: string };

export type BlogPost = {
  slug: string;
  title: string;
  category: "Playbooks" | "Product" | "WhatsApp API" | "Customer stories";
  date: string;
  readTime: string;
  excerpt: string;
  author: { name: string; role: string };
  body: BlogBlock[];
};

export const posts: BlogPost[] = [
  {
    slug: "whatsapp-pricing-2026-explained",
    title: "WhatsApp Business pricing in 2026, explained without the jargon",
    category: "WhatsApp API",
    date: "2026-11-24",
    readTime: "7 min read",
    excerpt:
      "Meta now charges per template message instead of per conversation. Here is what changed, what is free, and how to keep your monthly bill predictable.",
    author: { name: "Ishaan Verma", role: "Product Marketing" },
    body: [
      { t: "p", text: "If you send WhatsApp messages through the Business API, Meta's pricing decides a big share of your cost. The model moved from per-conversation to per-message billing, and many teams are still unsure what they actually pay for." },
      { t: "h2", text: "What you pay for" },
      { t: "p", text: "Meta charges when you send a template message, which is any message you start outside the 24-hour customer service window. The price depends on the template category and the recipient's country." },
      { t: "ul", items: ["Marketing templates: promotions, launches, offers and re-engagement.", "Utility templates: order updates, reminders and account alerts.", "Authentication templates: one-time passwords and login codes."] },
      { t: "h2", text: "What is free" },
      { t: "p", text: "Replies inside the 24-hour service window are free, including free-form text and media. Utility templates sent inside an open service window are also free. And when a customer messages you from a Click-to-WhatsApp ad, the window stays open for 72 hours." },
      { t: "callout", text: "Rule of thumb: the cheapest message is the one your customer asked for. Design journeys that invite replies, then answer inside the window." },
      { t: "h2", text: "Four ways to keep costs predictable" },
      { t: "ol", items: ["Classify templates honestly. Misclassified templates get recategorised by Meta, usually to marketing.", "Use Click-to-WhatsApp ads for acquisition so follow-ups fall inside the free 72-hour window.", "Retarget only non-readers instead of resending to an entire segment.", "Watch spend by category in your OmniConnect wallet report every week."] },
      { t: "h2", text: "How OmniConnect bills Meta charges" },
      { t: "p", text: "We pass Meta's charges through at cost from a prepaid wallet, separate from your plan. You can see every charge by template, category and country, so finance never gets a surprise." },
    ],
  },
  {
    slug: "abandoned-cart-recovery-playbook",
    title: "The abandoned cart playbook: three WhatsApp messages that bring buyers back",
    category: "Playbooks",
    date: "2026-11-10",
    readTime: "6 min read",
    excerpt: "Timing, copy and incentives for a three-step WhatsApp cart recovery sequence that recovers up to one in five lost checkouts.",
    author: { name: "Ananya Rao", role: "Growth Lead" },
    body: [
      { t: "p", text: "Most abandoned carts aren't lost sales, they are interrupted ones. A phone call, a slow payment page or a moment of doubt. WhatsApp reaches people where the interruption happened." },
      { t: "h2", text: "Message one: the gentle reminder (after 30 minutes)" },
      { t: "p", text: "Show the product image, the name and a single button back to checkout. No discount yet. Many shoppers simply forgot." },
      { t: "h2", text: "Message two: answer the doubt (after 6 hours)" },
      { t: "p", text: "Address the common reasons people hesitate: delivery time, returns and payment options. Add a quick-reply button to talk to a person." },
      { t: "h2", text: "Message three: the incentive (after 24 hours)" },
      { t: "p", text: "If they still haven't bought, offer a small, time-bound incentive such as free shipping or a prepaid discount." },
      { t: "quote", text: "Our second message, the one that just answered delivery and returns questions, recovered more carts than the discount did." },
      { t: "h2", text: "Measure the right thing" },
      { t: "ul", items: ["Recovery rate: recovered orders divided by carts messaged.", "Revenue per message sent, after Meta charges.", "Opt-out rate, to make sure you aren't overdoing it."] },
    ],
  },
  {
    slug: "click-to-whatsapp-ads-guide",
    title: "Click-to-WhatsApp ads: a practical setup guide for 2026",
    category: "Playbooks",
    date: "2026-10-28",
    readTime: "8 min read",
    excerpt: "How to structure campaigns, write welcome flows that qualify and track cost per sale for ads that open a chat instead of a landing page.",
    author: { name: "Ishaan Verma", role: "Product Marketing" },
    body: [
      { t: "p", text: "Click-to-WhatsApp ads replace the landing page with a conversation. Done well, they lower cost per lead and give your team a direct line to every prospect." },
      { t: "h2", text: "Structure campaigns by intent" },
      { t: "p", text: "Group ads by what the person wants: browse products, get a quote, book a demo. Each intent gets its own welcome flow." },
      { t: "h2", text: "Write a welcome flow that qualifies" },
      { t: "ol", items: ["Thank them and restate the ad's promise.", "Ask one question with buttons, not free text.", "Deliver value immediately: a brochure, a price, a slot.", "Route qualified leads to a person within minutes."] },
      { t: "h2", text: "Track beyond cost per conversation" },
      { t: "p", text: "Import ad spend into OmniConnect and look at cost per qualified lead and cost per sale. Cheap conversations that never buy are not cheap." },
      { t: "callout", text: "Use the 72-hour free window: follow-ups to ad leads within three days carry no template charge." },
    ],
  },
  {
    slug: "ai-agent-handoff-best-practices",
    title: "When should your AI agent hand a chat to a human?",
    category: "Product",
    date: "2026-10-14",
    readTime: "5 min read",
    excerpt: "Five handoff triggers we recommend, and how to make the transition feel seamless to the customer and the agent.",
    author: { name: "Priya Desai", role: "AI Product Manager" },
    body: [
      { t: "p", text: "An AI agent that never hands off frustrates customers. One that hands off too often frustrates your team. The right triggers make the difference." },
      { t: "h2", text: "Five triggers that work" },
      { t: "ul", items: ["The customer asks for a person, in any phrasing.", "The agent's confidence drops below your threshold.", "The topic is on your escalation list, such as refunds over a set amount.", "Sentiment turns negative across two messages.", "The customer is tagged VIP or has an open high-value deal."] },
      { t: "h2", text: "Make the handoff invisible" },
      { t: "p", text: "OmniConnect writes a short summary when it hands over, so the agent never asks the customer to repeat themselves. Tell the customer who is joining and roughly when." },
    ],
  },
  {
    slug: "team-inbox-sla-setup",
    title: "Setting first-response SLAs your WhatsApp team can actually hit",
    category: "Product",
    date: "2026-09-30",
    readTime: "5 min read",
    excerpt: "How to choose realistic response targets, configure business hours and use SLA timers so nothing slips.",
    author: { name: "Farah Siddiqui", role: "Customer Experience" },
    body: [
      { t: "p", text: "Customers expect a WhatsApp reply in minutes, not hours. An SLA turns that expectation into something your team can see and manage." },
      { t: "h2", text: "Start with your current numbers" },
      { t: "p", text: "Look at your median first-response time over the last month. Set the first SLA slightly better than that, then tighten it as automation takes on volume." },
      { t: "h2", text: "Configure it in OmniConnect" },
      { t: "ol", items: ["Set business hours per team.", "Choose first-response and resolution targets.", "Turn on breach warnings at 80% of the target.", "Pick who gets notified when a chat breaches."] },
    ],
  },
  {
    slug: "loomcraft-whatsapp-commerce-story",
    title: "How Loomcraft moved 40% of COD orders to prepaid with WhatsApp",
    category: "Customer stories",
    date: "2026-09-12",
    readTime: "4 min read",
    excerpt: "A handloom D2C brand cut refused deliveries and lifted cash flow with a simple COD confirmation flow.",
    author: { name: "Ananya Rao", role: "Growth Lead" },
    body: [
      { t: "p", text: "Loomcraft sells handwoven textiles across India, and most of its customers prefer cash on delivery. Refused COD parcels were eating into margins." },
      { t: "h2", text: "The flow" },
      { t: "p", text: "Every COD order now triggers a WhatsApp message asking the customer to confirm, with an option to pay now via UPI for a small discount." },
      { t: "quote", text: "Four in ten COD customers choose to pay upfront when it is one tap away. Refusals dropped by half." },
      { t: "h2", text: "Results after 90 days" },
      { t: "ul", items: ["40% of COD orders converted to prepaid.", "52% fewer refused deliveries.", "18% of abandoned carts recovered."] },
    ],
  },
];

export const getPost = (slug: string) => posts.find((p) => p.slug === slug);
export const postSlugs = posts.map((p) => p.slug);
export const blogCategories = ["All", ...Array.from(new Set(posts.map((p) => p.category)))] as const;

export const relatedPosts = (slug: string, limit = 3) => {
  const post = getPost(slug);
  if (!post) return [];
  const same = posts.filter((p) => p.slug !== slug && p.category === post.category);
  const rest = posts.filter((p) => p.slug !== slug && p.category !== post.category);
  return [...same, ...rest].slice(0, limit);
};

export function formatDate(iso: string) {
  return new Intl.DateTimeFormat("en-IN", { day: "numeric", month: "short", year: "numeric", timeZone: "UTC" }).format(new Date(`${iso}T00:00:00Z`));
}

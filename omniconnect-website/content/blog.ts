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
  category: "Playbooks" | "Product" | "WhatsApp API";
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
    author: { name: "OmniConnect team", role: "Product Marketing" },
    body: [
      { t: "p", text: "If you send WhatsApp messages through the Business API, Meta's pricing decides a big share of your cost. The model moved from per-conversation to per-message billing, and many teams are still unsure what they actually pay for." },
      { t: "h2", text: "What you pay for" },
      { t: "p", text: "Meta charges when you send a template message, which is any message you start outside the 24-hour customer service window. The price depends on the template category and the recipient's country." },
      { t: "ul", items: ["Marketing templates: promotions, launches, offers and re-engagement.", "Utility templates: order updates, reminders and account alerts.", "Authentication templates: one-time passwords and login codes."] },
      { t: "h2", text: "What is free" },
      { t: "p", text: "Replies inside the 24-hour service window are free, including free-form text and media. Utility templates sent inside an open service window are also free." },
      { t: "callout", text: "Rule of thumb: the cheapest message is the one your customer asked for. Design journeys that invite replies, then answer inside the window." },
      { t: "h2", text: "Four ways to keep costs predictable" },
      { t: "ol", items: ["Classify templates honestly. Misclassified templates get recategorised by Meta, usually to marketing.", "Invite replies with QR codes and click-to-chat links, so follow-ups fall inside the free service window.", "Send to a focused segment instead of resending to everyone.", "Review spend by category in Meta's billing reports every week."] },
      { t: "h2", text: "How OmniConnect bills Meta charges" },
      { t: "p", text: "Meta bills its messaging charges directly to your own WhatsApp Business Account, separate from your OmniConnect plan. We add no markup, and campaign analytics show how many messages each send delivered." },
    ],
  },
  {
    slug: "abandoned-cart-recovery-playbook",
    title: "The abandoned cart playbook: three WhatsApp messages that bring buyers back",
    category: "Playbooks",
    date: "2026-11-10",
    readTime: "6 min read",
    excerpt: "Timing, copy and incentives for a three-step WhatsApp cart recovery sequence that brings interrupted buyers back to checkout.",
    author: { name: "OmniConnect team", role: "Growth" },
    body: [
      { t: "p", text: "Most abandoned carts aren't lost sales, they are interrupted ones. A phone call, a slow payment page or a moment of doubt. WhatsApp reaches people where the interruption happened." },
      { t: "h2", text: "Message one: the gentle reminder (after 30 minutes)" },
      { t: "p", text: "Show the product image, the name and a single button back to checkout. No discount yet. Many shoppers simply forgot." },
      { t: "h2", text: "Message two: answer the doubt (after 6 hours)" },
      { t: "p", text: "Address the common reasons people hesitate: delivery time, returns and payment options. Add a quick-reply button to talk to a person." },
      { t: "h2", text: "Message three: the incentive (after 24 hours)" },
      { t: "p", text: "If they still haven't bought, offer a small, time-bound incentive such as free shipping or a prepaid discount." },
      { t: "callout", text: "Don't lead with the discount. A message that answers delivery and returns questions may be enough, so test it before giving margin away." },
      { t: "h2", text: "Measure the right thing" },
      { t: "ul", items: ["Recovery rate: recovered orders divided by carts messaged.", "Revenue per message sent, after Meta charges.", "Opt-out rate, to make sure you aren't overdoing it."] },
    ],
  },
  {
    slug: "ai-agent-handoff-best-practices",
    title: "When should your AI agent hand a chat to a human?",
    category: "Product",
    date: "2026-10-14",
    readTime: "5 min read",
    excerpt: "Five handoff triggers we recommend, and how to make the transition feel seamless to the customer and the agent.",
    author: { name: "OmniConnect team", role: "Product" },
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
    title: "Setting first-response targets your WhatsApp team can actually hit",
    category: "Product",
    date: "2026-09-30",
    readTime: "5 min read",
    excerpt: "How to choose a realistic response-time target, track it with inbox reports and use business hours and away messages so customers know when to expect a reply.",
    author: { name: "OmniConnect team", role: "Customer Experience" },
    body: [
      { t: "p", text: "Customers expect a WhatsApp reply in minutes, not hours. A clear first-response target turns that expectation into something your team can agree on and check." },
      { t: "h2", text: "Start with your current numbers" },
      { t: "p", text: "Open the inbox analytics report and look at your average first response time by agent and team over the last month. Set your first target slightly better than that, then tighten it as chatbots and the AI agent take on more volume." },
      { t: "h2", text: "Set it up in OmniConnect" },
      { t: "ol", items: ["Set your business hours so the team's working window is clear.", "Write an away message that tells customers when they will hear back.", "Assign new chats to an agent or team so every conversation has an owner.", "Save canned responses for the questions you answer every day.", "Review first response and resolution time by agent and team each week."] },
      { t: "callout", text: "The target is a team agreement rather than a timer. The inbox reports show how close you are to it, week by week." },
    ],
  },
  {
    slug: "cod-to-prepaid-whatsapp-playbook",
    title: "COD to prepaid: a WhatsApp confirmation flow for cash-on-delivery orders",
    category: "Playbooks",
    date: "2026-09-12",
    readTime: "4 min read",
    excerpt: "How a simple confirmation message with a pay-now option can cut refused deliveries and bring cash in sooner.",
    author: { name: "OmniConnect team", role: "Growth" },
    body: [
      { t: "p", text: "Many shoppers in India prefer cash on delivery, and refused COD parcels eat into margins. A short WhatsApp message after each COD order gives customers a chance to confirm, or to pay upfront instead." },
      { t: "h2", text: "The flow" },
      { t: "p", text: "Every COD order triggers a WhatsApp message asking the customer to confirm, with an option to pay now through a payment link or UPI QR code, optionally for a small discount." },
      { t: "ol", items: ["Trigger the message from the new-order event in your store.", "Offer two buttons: confirm COD, or pay now.", "Send a payment link or UPI QR code to anyone who chooses to pay now.", "Tag unconfirmed orders so the team can follow up before dispatch."] },
      { t: "h2", text: "What to measure" },
      { t: "ul", items: ["Share of COD orders confirmed before dispatch.", "Share of COD orders switched to prepaid.", "Refused deliveries, compared with the period before the flow."] },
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

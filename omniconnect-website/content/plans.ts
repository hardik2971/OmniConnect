/**
 * Pricing source of truth: plan card, "what's included" table, FAQ and Offer JSON-LD.
 *
 * Mirrors the billing in the OmniConnect API (`PlanCatalog`): one plan, "pro",
 * billed monthly or yearly, with a 14-day free trial and no card required.
 * Amounts are pre-tax list prices and exclude Meta's messaging charges.
 */
export type Cycle = "monthly" | "yearly";
export type Currency = "INR" | "USD" | "EUR";

export type PlanPrice = { monthly: number; yearly: number };

export type Plan = {
  /** Plan id the app expects in the signup `plan` query param. */
  id: "pro";
  name: string;
  blurb: string;
  /** Total charged per billing cycle, per currency. */
  prices: Record<Currency, PlanPrice>;
  seats: string;
  features: string[];
  cta: { label: string };
};

export const plan: Plan = {
  id: "pro",
  name: "Pro",
  blurb: "Every OmniConnect feature for your whole team, on one simple plan.",
  prices: {
    INR: { monthly: 1000, yearly: 10000 },
    USD: { monthly: 10.99, yearly: 109 },
    EUR: { monthly: 9.99, yearly: 99 },
  },
  seats: "Unlimited team members",
  features: [
    "Official WhatsApp Cloud API with Embedded Signup",
    "Multi-agent team inbox with routing, tags and notes",
    "WhatsApp Business calling in the browser",
    "Unlimited broadcast campaigns with open and read tracking",
    "Unlimited chatbots, WhatsApp Flows and knowledge base",
    "Keyword auto-replies, sequences and drips",
    "WhatsApp catalogue and in-chat payments",
    "1,000 AI agent replies a month",
    "Inbox and call analytics with scheduled reports",
    "Phone-number masking and granular roles",
    "Shopify, HubSpot, Google Sheets, Razorpay and Creem",
    "REST API (20M calls a month) and unlimited webhooks",
    "Priority email and chat support",
  ],
  cta: { label: "Start 14-day free trial" },
};

export const currencies: { id: Currency; symbol: string; locale: string; note: string }[] = [
  { id: "USD", symbol: "$", locale: "en-US", note: "Prices exclude applicable taxes." },
  { id: "INR", symbol: "₹", locale: "en-IN", note: "For businesses in India. Prices exclude GST." },
  { id: "EUR", symbol: "€", locale: "en-IE", note: "Prices exclude applicable taxes." },
];

/** Format a plan amount in its currency, keeping cents only when the amount has them. */
export function formatPrice(amount: number, currency: Currency) {
  const c = currencies.find((x) => x.id === currency)!;
  const digits = Number.isInteger(amount) ? 0 : 2;
  return new Intl.NumberFormat(c.locale, { minimumFractionDigits: digits, maximumFractionDigits: digits }).format(amount);
}

export type IncludedGroup = { group: string; rows: { label: string; value: string | true }[] };

/** Everything the Pro plan unlocks, grouped for the pricing page table. */
export const included: IncludedGroup[] = [
  {
    group: "Inbox and calling",
    rows: [
      { label: "Team members", value: "Unlimited" },
      { label: "Multi-agent shared inbox with auto-routing", value: true },
      { label: "Tags, notes and operator reports", value: true },
      { label: "WhatsApp Business calling in the browser", value: true },
      { label: "Lead capture from WhatsApp chats", value: true },
    ],
  },
  {
    group: "Campaigns and automation",
    rows: [
      { label: "Broadcast campaigns", value: "Unlimited" },
      { label: "Carousel and limited-time-offer templates", value: true },
      { label: "Dynamic segments", value: "Unlimited" },
      { label: "Chatbots (visual flow builder)", value: "Unlimited" },
      { label: "WhatsApp Flows and knowledge base", value: true },
      { label: "Keyword auto-replies, sequences and drips", value: true },
      { label: "Automation triggers", value: "5,000 a month" },
      { label: "AI agent replies (Gemini, OpenAI or Claude)", value: "1,000 a month" },
      { label: "AI copywriter", value: true },
    ],
  },
  {
    group: "Commerce and payments",
    rows: [
      { label: "WhatsApp catalogue", value: true },
      { label: "In-chat payments with Razorpay (UPI) and Creem", value: true },
    ],
  },
  {
    group: "Integrations, API and security",
    rows: [
      { label: "Shopify, HubSpot and Google Sheets", value: true },
      { label: "Contacts", value: "Unlimited" },
      { label: "Public REST API calls", value: "20M a month" },
      { label: "Webhook endpoints", value: "Unlimited" },
      { label: "Inbox and call analytics with scheduled reports", value: true },
      { label: "Phone-number masking and granular roles", value: true },
      { label: "IP allow-listing", value: true },
      { label: "Support", value: "Priority email and chat" },
    ],
  },
];

export const pricingFaqs = [
  {
    q: "Is there a free trial?",
    a: "Yes. Every workspace starts with a 14-day free trial of the full Pro plan, with no card required. You can connect a real number and send live messages during the trial.",
  },
  {
    q: "What does the Pro plan cost?",
    a: "US$10.99 a month or US$109 a year, €9.99 a month or €99 a year, or for businesses in India ₹1,000 a month or ₹10,000 a year. Prices exclude taxes and Meta's messaging charges.",
  },
  {
    q: "What are Meta messaging charges?",
    a: "Meta charges per template message, priced by category (marketing, utility, authentication) and the customer's country. Meta bills these to your own WhatsApp Business Account, and OmniConnect adds no markup.",
  },
  {
    q: "How much do I save with yearly billing?",
    a: "Yearly billing costs about the same as ten months, so you get roughly two months free. It is charged once a year in advance.",
  },
  {
    q: "Are any features locked to a higher tier?",
    a: "No. There is one plan, and an active subscription or trial unlocks every feature. Monthly allowances are 1,000 AI agent replies, 5,000 automation triggers and 20 million API calls.",
  },
  {
    q: "Do prices include tax?",
    a: "No. Prices are shown before tax. GST is added for businesses in India, and applicable taxes are added elsewhere.",
  },
];

/** Offer entries for SoftwareApplication JSON-LD: every currency and billing cycle. */
export const planOffers = (Object.keys(plan.prices) as Currency[]).flatMap((currency) =>
  (["monthly", "yearly"] as const).map((cycle) => ({
    name: `${plan.name} (${cycle})`,
    price: plan.prices[currency][cycle],
    currency,
  })),
);

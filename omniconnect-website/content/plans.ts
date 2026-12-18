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
    "Inbox for WhatsApp, Instagram, Messenger, Telegram, SMS, email and website chat",
    "Assignment, notes, tags, quick replies and channel access per teammate",
    "WhatsApp calling in the browser",
    "Phone lines with Twilio or Exotel: IVR, voice bots, voice campaigns and recordings",
    "Unlimited campaigns on any channel, with fallbacks, drips and sequences",
    "Email templates and email campaigns",
    "Unlimited chatbots, WhatsApp Flows and knowledge bases",
    "AI agent, AI Copilot and reply suggestions",
    "Your own OpenAI, Claude or Gemini keys with spending limits",
    "Comment to DM for Instagram and Facebook",
    "Meta ads builder with lead sync",
    "Catalogue, payments, Shopify and WooCommerce",
    "CRM pipelines, HubSpot, Salesforce and Zoho CRM",
    "Bookings with Google Calendar per staff member",
    "Analytics, scheduled reports, roles and 2-step sign-in",
    "REST API and webhooks",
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
    group: "Inbox and channels",
    rows: [
      { label: "Team members", value: "Unlimited" },
      { label: "WhatsApp, Instagram, Messenger, Telegram, SMS, email and website chat", value: true },
      { label: "Shared inbox with auto-routing, channel tabs and channel access per teammate", value: true },
      { label: "Tags, notes, quick replies with attachments and operator reports", value: true },
      { label: "AI reply suggestions and chat summaries", value: true },
      { label: "WhatsApp groups", value: true },
    ],
  },
  {
    group: "Calls and voice",
    rows: [
      { label: "WhatsApp Business calling in the browser", value: true },
      { label: "Phone lines with Twilio or Exotel", value: "Unlimited" },
      { label: "Voice flows (IVR), AI voice bots and voice campaigns", value: true },
      { label: "Call recordings, voicemail and live calls", value: true },
      { label: "Click-to-call and team ringing with Exotel", value: true },
    ],
  },
  {
    group: "Campaigns, AI and automation",
    rows: [
      { label: "Campaigns on any channel, with fallback channels", value: "Unlimited" },
      { label: "Email templates and email campaigns with unsubscribe", value: true },
      { label: "Dynamic segments", value: "Unlimited" },
      { label: "Chatbots (visual flow builder) and WhatsApp Flows", value: "Unlimited" },
      { label: "Rules, keyword replies, drips and sequences", value: true },
      { label: "Automation runs", value: "5,000 a month" },
      { label: "AI agent replies on the built-in AI", value: "1,000 a month" },
      { label: "AI agent replies on your own AI key", value: "Not capped by the plan" },
      { label: "AI Copilot and AI copywriter", value: true },
      { label: "Comment to DM for Instagram and Facebook", value: true },
    ],
  },
  {
    group: "Ads, commerce and CRM",
    rows: [
      { label: "Meta ads builder with Instant Form lead sync", value: true },
      { label: "WhatsApp catalogue and storefront", value: true },
      { label: "Payments with Razorpay (UPI) and Creem", value: true },
      { label: "Shopify and WooCommerce", value: true },
      { label: "Abandoned carts and discount codes", value: true },
      { label: "Pipelines and deals", value: true },
      { label: "HubSpot, Salesforce and Zoho CRM", value: true },
      { label: "Bookings with Google Calendar", value: true },
      { label: "Contacts", value: "Unlimited" },
    ],
  },
  {
    group: "Platform and security",
    rows: [
      { label: "Inbox, call and campaign analytics with scheduled reports", value: true },
      { label: "Roles, channel access and phone-number masking", value: true },
      { label: "2-step sign-in", value: true },
      { label: "Your own AI keys with spending limits", value: true },
      { label: "Public REST API calls", value: "20M a month" },
      { label: "Webhook endpoints", value: "Unlimited" },
      { label: "IP allow-listing for API keys", value: true },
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
    q: "Are Twilio, Exotel, Meta ad spend and my own AI keys included?",
    a: "No. Phone lines, SMS, ad spend and your own AI keys run on your own accounts, and those providers bill you directly. OmniConnect adds no markup. The built-in AI is included up to the monthly allowance.",
  },
  {
    q: "How much do I save with yearly billing?",
    a: "Yearly billing costs about the same as ten months, so you get roughly two months free. It is charged once a year in advance.",
  },
  {
    q: "Is any feature left out of Pro?",
    a: "No. Pro, and every trial, includes every feature. Monthly allowances are 1,000 AI agent replies on the built-in AI, 5,000 automation runs and 20 million API calls. Replies on your own AI key don't count toward the AI allowance. Need more? Talk to sales.",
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

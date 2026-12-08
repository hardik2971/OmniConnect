/**
 * Pricing source of truth: plan cards, comparison table, FAQ and Offer JSON-LD.
 * Prices are in INR per month, excluding GST and Meta conversation charges.
 */
export type Plan = {
  id: "starter" | "growth" | "pro" | "enterprise";
  name: string;
  blurb: string;
  /** Per month when billed monthly. `null` = custom pricing. */
  monthly: number | null;
  /** Per month when billed yearly. */
  yearly: number | null;
  seats: string;
  highlight?: boolean;
  features: string[];
  cta: { label: string; type: "signup" | "sales" };
};

export const plans: Plan[] = [
  {
    id: "starter",
    name: "Starter",
    blurb: "For small businesses getting their first WhatsApp number live.",
    monthly: 1999,
    yearly: 1599,
    seats: "3 team members",
    features: [
      "Official WhatsApp Business API",
      "Shared team inbox",
      "Unlimited broadcast campaigns",
      "2 no-code chatbot flows",
      "Shopify and Google Sheets",
      "Email support",
    ],
    cta: { label: "Start free trial", type: "signup" },
  },
  {
    id: "growth",
    name: "Growth",
    blurb: "For teams automating marketing and support at volume.",
    monthly: 4999,
    yearly: 3999,
    seats: "10 team members",
    highlight: true,
    features: [
      "Everything in Starter",
      "Unlimited chatbot flows",
      "AI agent with 2,000 replies a month",
      "Click-to-WhatsApp ad tracking",
      "Instagram automation",
      "Workflows and cart recovery",
      "Chat and email support",
    ],
    cta: { label: "Start free trial", type: "signup" },
  },
  {
    id: "pro",
    name: "Pro",
    blurb: "For sales-led teams that need calling, CRM sync and control.",
    monthly: 9999,
    yearly: 7999,
    seats: "25 team members",
    features: [
      "Everything in Growth",
      "WhatsApp Business Calling",
      "HubSpot, Salesforce and Zoho sync",
      "AI agent with 10,000 replies a month",
      "Commerce and Razorpay payments",
      "Custom roles and SLA rules",
      "Priority support",
    ],
    cta: { label: "Start free trial", type: "signup" },
  },
  {
    id: "enterprise",
    name: "Enterprise",
    blurb: "For large teams with security, scale and compliance needs.",
    monthly: null,
    yearly: null,
    seats: "Unlimited team members",
    features: [
      "Everything in Pro",
      "Multiple numbers and brands",
      "SSO and audit logs",
      "Data residency options",
      "99.95% uptime SLA",
      "Dedicated success manager",
    ],
    cta: { label: "Talk to sales", type: "sales" },
  },
];

export type ComparisonValue = boolean | string;
export type ComparisonRow = { label: string; values: [ComparisonValue, ComparisonValue, ComparisonValue, ComparisonValue] };
export type ComparisonGroup = { group: string; rows: ComparisonRow[] };

export const comparison: ComparisonGroup[] = [
  {
    group: "Inbox",
    rows: [
      { label: "Team members included", values: ["3", "10", "25", "Unlimited"] },
      { label: "WhatsApp numbers", values: ["1", "1", "3", "Custom"] },
      { label: "Instagram DMs in the inbox", values: [false, true, true, true] },
      { label: "Auto-assignment rules", values: ["Round-robin", "Rule-based", "Rule-based", "Rule-based"] },
      { label: "SLA timers", values: [false, true, true, true] },
      { label: "Mobile apps", values: [true, true, true, true] },
    ],
  },
  {
    group: "Campaigns and automation",
    rows: [
      { label: "Broadcast campaigns", values: ["Unlimited", "Unlimited", "Unlimited", "Unlimited"] },
      { label: "A/B testing", values: [false, true, true, true] },
      { label: "No-code chatbot flows", values: ["2", "Unlimited", "Unlimited", "Unlimited"] },
      { label: "AI agent replies per month", values: [false, "2,000", "10,000", "Custom"] },
      { label: "Workflows", values: ["5", "50", "Unlimited", "Unlimited"] },
      { label: "Click-to-WhatsApp ad tracking", values: [false, true, true, true] },
    ],
  },
  {
    group: "Voice and commerce",
    rows: [
      { label: "WhatsApp Business Calling", values: [false, false, true, true] },
      { label: "Catalogue and cart", values: [true, true, true, true] },
      { label: "Razorpay and UPI payments", values: [false, false, true, true] },
    ],
  },
  {
    group: "Integrations and security",
    rows: [
      { label: "Shopify, WooCommerce, Sheets", values: [true, true, true, true] },
      { label: "CRM sync", values: [false, "HubSpot", "All CRMs", "All CRMs"] },
      { label: "REST API and webhooks", values: [false, true, true, true] },
      { label: "SSO (SAML)", values: [false, false, false, true] },
      { label: "Audit logs", values: [false, false, "30 days", "Unlimited"] },
      { label: "Support", values: ["Email", "Chat and email", "Priority", "Dedicated manager"] },
    ],
  },
];

export const pricingFaqs = [
  {
    q: "Is there a free trial?",
    a: "Yes. Every self-serve plan starts with a 14-day free trial with no card required. You can connect a real number and send live messages during the trial.",
  },
  {
    q: "What are Meta conversation charges?",
    a: "Meta charges per template message, priced by category (marketing, utility, authentication) and the customer's country. OmniConnect passes these through at cost, with no markup, from a prepaid wallet.",
  },
  {
    q: "How much do I save with yearly billing?",
    a: "Yearly billing costs 20% less than paying month to month, and is charged once a year in advance.",
  },
  {
    q: "Can I change plans later?",
    a: "Upgrade at any time and the difference is prorated. Downgrades take effect at the start of your next billing cycle.",
  },
  {
    q: "Do prices include GST?",
    a: "Prices shown exclude 18% GST, which is added at checkout for Indian businesses. A GST invoice is issued for every payment.",
  },
  {
    q: "What happens if I need more team members?",
    a: "Add extra seats to any plan from your billing page. Enterprise plans include unlimited seats.",
  },
];

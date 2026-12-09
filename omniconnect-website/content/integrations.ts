export type IntegrationCategory = "Messaging" | "E-commerce" | "CRM" | "Payments" | "Productivity" | "AI" | "Developer";

export type Integration = {
  slug: string;
  name: string;
  category: IntegrationCategory;
  blurb: string;
  description: string;
  capabilities: string[];
  /** Tile colour for the monogram. */
  color: string;
  popular?: boolean;
};

export const integrations: Integration[] = [
  {
    slug: "whatsapp-cloud-api",
    name: "WhatsApp Cloud API",
    category: "Messaging",
    blurb: "The official WhatsApp Business platform, connected in minutes.",
    description:
      "Connect a new or existing number to Meta's WhatsApp Cloud API with Embedded Signup, without leaving OmniConnect. Messages, templates, WhatsApp Flows and Business calling all run on the official API.",
    capabilities: ["Meta Embedded Signup in a few minutes", "Template submission and approval status", "WhatsApp Flows forms", "WhatsApp Business calling in the browser"],
    color: "#25d366",
  },
  {
    slug: "shopify",
    name: "Shopify",
    category: "E-commerce",
    blurb: "Order updates, cart recovery and COD confirmation.",
    description:
      "Connect your Shopify store to sync orders and customers. Send order confirmations, shipping updates and abandoned-cart reminders on WhatsApp, and confirm cash-on-delivery orders in the chat.",
    capabilities: ["Abandoned cart recovery", "Order, shipping and delivery updates", "COD confirmation by WhatsApp reply", "Customer and order sync"],
    color: "#5e8e3e",
    popular: true,
  },
  {
    slug: "hubspot",
    name: "HubSpot",
    category: "CRM",
    blurb: "Contact sync and conversation logging.",
    description:
      "Sync WhatsApp contacts with HubSpot, log every conversation on the HubSpot timeline, and send WhatsApp messages from HubSpot workflows.",
    capabilities: ["Contact sync with HubSpot", "Conversations logged to the timeline", "WhatsApp actions in HubSpot workflows"],
    color: "#ff7a59",
    popular: true,
  },
  {
    slug: "razorpay",
    name: "Razorpay",
    category: "Payments",
    blurb: "UPI and card payments inside the chat.",
    description:
      "Connect your Razorpay account to send payment requests from the inbox or a chatbot flow, and update the conversation automatically when the customer pays.",
    capabilities: ["Payment requests with UPI and cards", "Collect payment as a chatbot step", "Payment status updates via webhooks", "Automatic confirmation on WhatsApp"],
    color: "#0c2451",
    popular: true,
  },
  {
    slug: "creem",
    name: "Creem",
    category: "Payments",
    blurb: "Collect international payments in the chat.",
    description:
      "Connect your Creem account to send payment requests to customers outside India from the inbox or a chatbot flow, with the payment status written back to the conversation.",
    capabilities: ["Payment requests from the inbox", "Collect payment as a chatbot step", "Payment status updates via webhooks"],
    color: "#111827",
  },
  {
    slug: "google-sheets",
    name: "Google Sheets",
    category: "Productivity",
    blurb: "Send leads and chatbot answers to a sheet.",
    description:
      "Add a Google Sheets step to any chatbot flow to append leads, form answers and order details to a spreadsheet your team already uses.",
    capabilities: ["Append rows from chatbot flows", "Map answers and contact fields to columns", "No code required"],
    color: "#0f9d58",
    popular: true,
  },
  {
    slug: "gemini",
    name: "Gemini",
    category: "AI",
    blurb: "Power AI agent replies with Google Gemini.",
    description:
      "Use Google Gemini as the model behind the OmniConnect AI agent and AI copywriter. Answers stay grounded in your knowledge base and hand off to your team when needed.",
    capabilities: ["AI agent replies grounded in your knowledge base", "AI copywriter for campaigns and templates", "Handoff to a person at any step"],
    color: "#1a73e8",
  },
  {
    slug: "openai",
    name: "OpenAI",
    category: "AI",
    blurb: "Power AI agent replies with OpenAI models.",
    description:
      "Use OpenAI models as the engine for the OmniConnect AI agent and AI copywriter, with answers grounded in your own knowledge base.",
    capabilities: ["AI agent replies grounded in your knowledge base", "AI copywriter for campaigns and templates", "Handoff to a person at any step"],
    color: "#10a37f",
    popular: true,
  },
  {
    slug: "claude",
    name: "Claude",
    category: "AI",
    blurb: "Power AI agent replies with Anthropic's Claude.",
    description:
      "Use Anthropic's Claude as the model behind the OmniConnect AI agent and AI copywriter, with answers grounded in your own knowledge base.",
    capabilities: ["AI agent replies grounded in your knowledge base", "AI copywriter for campaigns and templates", "Handoff to a person at any step"],
    color: "#d97757",
  },
  {
    slug: "webhooks",
    name: "Webhooks & REST API",
    category: "Developer",
    blurb: "Build anything with the OmniConnect API.",
    description:
      "Use the OmniConnect public REST API to send messages and manage contacts, conversations, templates and campaigns, and subscribe webhooks to message and contact events.",
    capabilities: ["Public REST API with scoped API keys", "Unlimited webhook endpoints", "20 million API calls a month", "Webhook steps inside chatbot flows"],
    color: "#0c1d19",
    popular: true,
  },
];

export const getIntegration = (slug: string) => integrations.find((i) => i.slug === slug);
export const integrationSlugs = integrations.map((i) => i.slug);
export const integrationCategories: ("All" | IntegrationCategory)[] = [
  "All",
  ...Array.from(new Set(integrations.map((i) => i.category))),
];

/** Brands shown in the "works with" marquee. Rendered as wordmarks, not logos. */
export const marqueeBrands = [
  "WhatsApp Cloud API",
  "Shopify",
  "HubSpot",
  "Razorpay",
  "Google Sheets",
  "Creem",
  "Gemini",
  "OpenAI",
  "Claude",
];

export type IntegrationCategory = "E-commerce" | "CRM" | "Payments" | "Productivity" | "Automation" | "Marketing" | "Support" | "Developer";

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
    slug: "shopify",
    name: "Shopify",
    category: "E-commerce",
    blurb: "Order updates, cart recovery and catalogue sync.",
    description:
      "Install the OmniConnect app from the Shopify App Store to sync products, customers and orders. Trigger order confirmations, shipping updates and abandoned-cart reminders on WhatsApp, and attribute revenue to campaigns.",
    capabilities: ["Abandoned cart recovery", "Order, shipping and delivery updates", "COD confirmation and prepaid conversion", "Catalogue sync for WhatsApp commerce", "Revenue attribution per campaign"],
    color: "#5e8e3e",
    popular: true,
  },
  {
    slug: "woocommerce",
    name: "WooCommerce",
    category: "E-commerce",
    blurb: "Send WooCommerce order events to WhatsApp.",
    description:
      "Connect your WooCommerce store with our plugin to send order notifications, recover carts and sync products to your WhatsApp catalogue.",
    capabilities: ["Order status notifications", "Cart recovery", "Product sync"],
    color: "#7f54b3",
  },
  {
    slug: "hubspot",
    name: "HubSpot",
    category: "CRM",
    blurb: "Two-way contact sync and conversation logging.",
    description:
      "Sync contacts and properties both ways, log every WhatsApp conversation on the HubSpot timeline, and trigger WhatsApp messages from HubSpot workflows.",
    capabilities: ["Two-way contact and property sync", "Conversations logged to the timeline", "WhatsApp actions in HubSpot workflows", "Deal-stage triggers"],
    color: "#ff7a59",
    popular: true,
  },
  {
    slug: "salesforce",
    name: "Salesforce",
    category: "CRM",
    blurb: "Log WhatsApp activity on leads, contacts and cases.",
    description:
      "Attach WhatsApp conversations to Salesforce leads, contacts and cases, and let reps start a chat from any record.",
    capabilities: ["Activity logging on records", "Start chats from Salesforce", "Lead creation from new conversations"],
    color: "#00a1e0",
  },
  {
    slug: "zoho-crm",
    name: "Zoho CRM",
    category: "CRM",
    blurb: "Create leads and sync conversations with Zoho.",
    description: "Create Zoho CRM leads from WhatsApp conversations and keep contact details and notes in sync.",
    capabilities: ["Lead creation", "Contact sync", "Notes and activity logging"],
    color: "#e42527",
  },
  {
    slug: "razorpay",
    name: "Razorpay",
    category: "Payments",
    blurb: "UPI and card payments inside the chat.",
    description:
      "Send Razorpay payment links and native WhatsApp payment requests, and update the conversation and order automatically when the customer pays.",
    capabilities: ["Payment links and UPI requests", "Payment status webhooks", "Automatic receipts on WhatsApp", "EMI and fee reminders"],
    color: "#0c2451",
    popular: true,
  },
  {
    slug: "stripe",
    name: "Stripe",
    category: "Payments",
    blurb: "Collect international payments via links.",
    description: "Generate Stripe payment links from the inbox or flows and get notified when payment succeeds.",
    capabilities: ["Payment links", "Payment success triggers", "Receipts on WhatsApp"],
    color: "#635bff",
  },
  {
    slug: "google-sheets",
    name: "Google Sheets",
    category: "Productivity",
    blurb: "Send leads to a sheet or message rows from one.",
    description:
      "Append new leads and form responses to a Google Sheet, or trigger WhatsApp messages whenever a row is added or updated.",
    capabilities: ["Append rows from flows", "Trigger messages on new rows", "Scheduled report exports"],
    color: "#0f9d58",
    popular: true,
  },
  {
    slug: "google-calendar",
    name: "Google Calendar",
    category: "Productivity",
    blurb: "Let customers book slots in chat.",
    description: "Show available slots in a WhatsApp flow and create calendar events with reminders automatically.",
    capabilities: ["Availability lookup", "Event creation", "Reminder messages"],
    color: "#4285f4",
  },
  {
    slug: "zapier",
    name: "Zapier",
    category: "Automation",
    blurb: "Connect OmniConnect to 7,000+ apps.",
    description: "Use OmniConnect triggers and actions in Zapier to connect WhatsApp to almost any tool your team uses.",
    capabilities: ["New message and new contact triggers", "Send template action", "Add tag and update contact actions"],
    color: "#ff4f00",
  },
  {
    slug: "make",
    name: "Make",
    category: "Automation",
    blurb: "Build visual automations with WhatsApp steps.",
    description: "Design multi-step scenarios in Make with OmniConnect modules for messages, contacts and tags.",
    capabilities: ["Message and contact modules", "Webhook triggers", "Error handling and retries"],
    color: "#6d00cc",
  },
  {
    slug: "meta-ads",
    name: "Meta Ads",
    category: "Marketing",
    blurb: "Click-to-WhatsApp ads, spend and audiences.",
    description:
      "Connect Meta Ads Manager to create Click-to-WhatsApp ads, import spend for cost-per-lead reporting and sync audiences for retargeting.",
    capabilities: ["Ad attribution per contact", "Spend import", "Custom audience sync"],
    color: "#0866ff",
    popular: true,
  },
  {
    slug: "instagram",
    name: "Instagram",
    category: "Marketing",
    blurb: "DMs, comments and mentions in the shared inbox.",
    description: "Connect an Instagram professional account to automate comment replies and DMs and manage them alongside WhatsApp.",
    capabilities: ["Comment-to-DM automation", "Shared inbox", "Story mention replies"],
    color: "#d62976",
  },
  {
    slug: "freshdesk",
    name: "Freshdesk",
    category: "Support",
    blurb: "Turn WhatsApp chats into tickets.",
    description: "Create and update Freshdesk tickets from WhatsApp conversations and reply from either tool.",
    capabilities: ["Ticket creation", "Two-way replies", "Status sync"],
    color: "#25c16f",
  },
  {
    slug: "zendesk",
    name: "Zendesk",
    category: "Support",
    blurb: "WhatsApp as a Zendesk channel.",
    description: "Route WhatsApp conversations into Zendesk and keep customer history in one place.",
    capabilities: ["Ticket creation", "Contact sync", "Conversation history"],
    color: "#03363d",
  },
  {
    slug: "webhooks",
    name: "Webhooks & REST API",
    category: "Developer",
    blurb: "Build anything with the OmniConnect API.",
    description:
      "Use the OmniConnect REST API to send messages, manage contacts and templates, and subscribe to webhooks for messages, status updates and flow events.",
    capabilities: ["Versioned REST endpoints", "Signed webhooks with retries", "Scoped API keys", "Sandbox number for testing"],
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
  "Shopify",
  "HubSpot",
  "Razorpay",
  "Google Sheets",
  "Zapier",
  "Salesforce",
  "WooCommerce",
  "Zoho",
  "Freshdesk",
  "Stripe",
  "Meta Ads",
  "Make",
];

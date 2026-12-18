export type IntegrationCategory =
  | "Channels"
  | "Voice & SMS"
  | "E-commerce"
  | "CRM"
  | "Payments"
  | "Advertising"
  | "Productivity"
  | "AI"
  | "Developer";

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
  /** Page headline; defaults to "<name> and OmniConnect, working together". */
  headline?: string;
  /** What the customer needs to bring, said plainly. */
  requires?: string;
  /** Three setup steps; a generic sign-in flow is used when left out. */
  setup?: [string, string][];
};

export const integrations: Integration[] = [
  {
    slug: "whatsapp-cloud-api",
    name: "WhatsApp Cloud API",
    category: "Channels",
    blurb: "The official WhatsApp Business platform, connected in minutes.",
    description:
      "Connect a new or existing number to Meta's WhatsApp Cloud API with Embedded Signup, without leaving OmniConnect. Messages, templates, WhatsApp Flows, groups and Business calling all run on the official API.",
    capabilities: ["Meta Embedded Signup in a few minutes", "Template submission and approval status", "WhatsApp Flows forms", "WhatsApp Business calling in the browser"],
    color: "#25d366",
    popular: true,
    setup: [
      ["Start the signup", "In OmniConnect, choose Connect WhatsApp and sign in with Facebook."],
      ["Pick your number", "Create or choose a WhatsApp Business account and verify the number with a code."],
      ["Start messaging", "Reply in the inbox, submit templates and send your first campaign."],
    ],
  },
  {
    slug: "instagram",
    name: "Instagram",
    category: "Channels",
    blurb: "Instagram DMs in the inbox, plus automatic comment replies.",
    description:
      "Connect the Instagram professional account linked to your Facebook Page. Direct messages arrive in the team inbox, and Comment to DM rules reply to comments on your posts and Reels and send a private message.",
    capabilities: ["Instagram DMs in the shared inbox", "Comment to DM on posts, Reels and live comments", "Chatbots and the AI agent on Instagram chats", "Campaigns to people who messaged you in the last 24 hours"],
    color: "#d62976",
    popular: true,
    requires: "An Instagram professional account linked to a Facebook Page you manage.",
    headline: "Instagram DMs and comments, answered by your team",
  },
  {
    slug: "messenger",
    name: "Facebook Messenger",
    category: "Channels",
    blurb: "Your Facebook Page inbox, next to WhatsApp.",
    description:
      "Connect your Facebook Page. Messenger conversations land in the team inbox with the same assignment, notes and quick replies, and comments on your Page posts can trigger a private reply.",
    capabilities: ["Messenger chats in the shared inbox", "Comment to DM on Page posts", "Chatbots and the AI agent on Messenger", "Click-to-Messenger ads"],
    color: "#0866ff",
    requires: "A Facebook Page you manage.",
    headline: "Facebook Messenger in your shared inbox",
  },
  {
    slug: "telegram",
    name: "Telegram",
    category: "Channels",
    blurb: "Answer your Telegram bot's chats from the same inbox.",
    description:
      "Connect a Telegram bot with its token. Messages people send to the bot arrive in the team inbox, where your team, chatbots and the AI agent can reply.",
    capabilities: ["Telegram chats in the shared inbox", "Chatbots and the AI agent on Telegram", "Campaigns to people who wrote to your bot"],
    color: "#229ed9",
    requires: "A Telegram bot you create with BotFather.",
    headline: "Telegram chats in your shared inbox",
    setup: [
      ["Create a bot", "Make a bot in Telegram with BotFather and copy its token."],
      ["Connect it", "In OmniConnect, add Telegram as a channel and paste the token."],
      ["Reply from the inbox", "New Telegram chats appear next to WhatsApp."],
    ],
  },
  {
    slug: "email",
    name: "Email (IMAP and SMTP)",
    category: "Channels",
    blurb: "Any mailbox, answered in the team inbox and used for campaigns.",
    description:
      "Connect a mailbox with its IMAP and SMTP details. New email becomes a conversation in the team inbox, replies go out from your own address, and you can send email campaigns built from templates.",
    capabilities: ["Email conversations in the shared inbox", "Email templates with a block editor", "Email campaigns with one-click unsubscribe", "Email as a fallback channel for campaigns"],
    color: "#7c5cff",
    requires: "A mailbox that supports IMAP and SMTP. Many providers ask for an app password.",
    headline: "Email in the same inbox as your chats",
    setup: [
      ["Add an email channel", "In OmniConnect, add Email as a channel."],
      ["Enter mailbox details", "Type your IMAP and SMTP settings. Both are tested before saving."],
      ["Reply and send", "Answer email in the inbox and send campaigns from your address."],
    ],
  },
  {
    slug: "twilio",
    name: "Twilio",
    category: "Voice & SMS",
    blurb: "SMS and phone lines with voice bots, phone menus and voice campaigns.",
    description:
      "Connect your Twilio account to send and receive SMS in the inbox and to answer calls on your Twilio numbers with phone menus or an AI voice bot. Run voice campaigns and keep recordings and voicemail with each call.",
    capabilities: ["Two-way SMS in the shared inbox", "Phone menus (IVR) built on the flow canvas", "AI voice bots and voice campaigns", "Call recordings, voicemail and live calls"],
    color: "#f22f46",
    popular: true,
    requires: "Your own Twilio account and phone number. Twilio bills SMS and call charges to you.",
    headline: "Twilio SMS and phone lines, run from OmniConnect",
    setup: [
      ["Copy your keys", "Find your Account SID and auth token in Twilio."],
      ["Connect a number", "Add it in OmniConnect as an SMS channel or a phone line."],
      ["Choose what answers", "Send texts from the inbox, or link a voice flow or voice bot."],
    ],
  },
  {
    slug: "exotel",
    name: "Exotel",
    category: "Voice & SMS",
    blurb: "Indian SMS and calls: click-to-call from your phone and calls that ring your team.",
    description:
      "Connect your Exotel account to send and receive SMS, with DLT details for India, and to use your ExoPhone for calls. Press call in OmniConnect and your own phone rings first, then the customer. Incoming calls ring the teammates you choose.",
    capabilities: ["Two-way SMS with DLT entity and template IDs", "Click-to-call that rings your phone first", "Incoming calls ring your team's phones", "Call recordings and minutes per line"],
    color: "#1f4fbf",
    requires: "Your own Exotel account and ExoPhone. Exotel bills SMS and call charges to you.",
    headline: "Exotel SMS and calls, run from OmniConnect",
    setup: [
      ["Copy your keys", "Find your API key, token and account SID in Exotel."],
      ["Connect your ExoPhone", "Add it in OmniConnect as an SMS channel or a phone line."],
      ["Choose who rings", "Pick the teammates or numbers that take calls."],
    ],
  },
  {
    slug: "shopify",
    name: "Shopify",
    category: "E-commerce",
    blurb: "Orders, abandoned carts, fulfilment and discount codes.",
    description:
      "Connect your Shopify store to see and import orders, mark them fulfilled with tracking, and create discount codes that work in your store. Send order updates and abandoned-cart reminders, and confirm cash-on-delivery orders in the chat.",
    capabilities: ["Abandoned cart reminders and recovery report", "Order updates and COD confirmation", "Fulfil orders with tracking from OmniConnect", "Discount codes created in your store"],
    color: "#5e8e3e",
    popular: true,
    requires: "A Shopify store.",
  },
  {
    slug: "woocommerce",
    name: "WooCommerce",
    category: "E-commerce",
    blurb: "WooCommerce orders and order messages on WhatsApp.",
    description:
      "Connect your WooCommerce store with its REST API keys. Orders appear next to your other orders in OmniConnect, and order messages keep customers updated on WhatsApp.",
    capabilities: ["WooCommerce orders in the all-orders list", "Order update messages", "Order sync on demand"],
    color: "#7f54b3",
    requires: "A WooCommerce store and its REST API consumer key and secret.",
    setup: [
      ["Create API keys", "In WooCommerce, create a REST API key with Read/Write access."],
      ["Connect your store", "Paste the store address, key and secret in OmniConnect."],
      ["Switch on order messages", "Choose which order updates customers receive."],
    ],
  },
  {
    slug: "hubspot",
    name: "HubSpot",
    category: "CRM",
    blurb: "Contact sync, timeline logging and WhatsApp in HubSpot workflows.",
    description:
      "Sync contacts with HubSpot using your own field mapping, log conversations on the HubSpot timeline, and send WhatsApp messages from HubSpot workflows.",
    capabilities: ["Contact sync with field mapping", "Conversations logged to the timeline", "WhatsApp actions in HubSpot workflows"],
    color: "#ff7a59",
    popular: true,
    requires: "A HubSpot account.",
  },
  {
    slug: "salesforce",
    name: "Salesforce",
    category: "CRM",
    blurb: "Keep Salesforce contacts in step with your conversations.",
    description:
      "Connect Salesforce and choose which OmniConnect fields fill which Salesforce fields, such as name, email, phone, company, tags and lead source.",
    capabilities: ["Contact sync to Salesforce", "Field mapping you control", "Defaults you can reset at any time"],
    color: "#00a1e0",
    requires: "A Salesforce account with API access.",
  },
  {
    slug: "zoho-crm",
    name: "Zoho CRM",
    category: "CRM",
    blurb: "Sync contacts with Zoho CRM using your own field mapping.",
    description:
      "Connect Zoho CRM and map OmniConnect contact fields to Zoho fields, so new leads and updates from chats reach your sales team's CRM.",
    capabilities: ["Contact sync to Zoho CRM", "Field mapping you control", "Custom fields supported"],
    color: "#e42527",
    requires: "A Zoho CRM account.",
  },
  {
    slug: "razorpay",
    name: "Razorpay",
    category: "Payments",
    blurb: "UPI and card payments inside the chat.",
    description:
      "Connect your Razorpay account to send payment links and UPI QR codes from the inbox or a chatbot flow, and update the conversation automatically when the customer pays.",
    capabilities: ["Payment links with UPI and cards", "UPI QR codes", "Collect payment as a chatbot step", "Payment status written back automatically"],
    color: "#0c2451",
    popular: true,
    requires: "Your own Razorpay account. Payments go straight to it.",
  },
  {
    slug: "creem",
    name: "Creem",
    category: "Payments",
    blurb: "Collect international payments in the chat.",
    description:
      "Connect your Creem account to send payment requests to customers outside India from the inbox or a chatbot flow, with the payment status written back to the conversation.",
    capabilities: ["Payment requests from the inbox", "Collect payment as a chatbot step", "Payment status updates"],
    color: "#111827",
    requires: "Your own Creem account.",
  },
  {
    slug: "meta-ads",
    name: "Meta Ads",
    category: "Advertising",
    blurb: "Build Facebook and Instagram ads and sync Instant Form leads.",
    description:
      "Connect your Meta ad account to build campaigns that open WhatsApp, Messenger or Instagram chats, drive traffic, collect leads with Instant Forms, sell or build awareness. Target by interests, cities and saved audiences, choose placements, and receive new leads as contacts.",
    capabilities: ["Click to WhatsApp, Messenger and Instagram ads", "Lead ads with Instant Form lead sync", "Interest, location and saved-audience targeting", "Automatic or manual placements"],
    color: "#0866ff",
    popular: true,
    requires: "Your own Meta ad account and a Facebook Page. Meta bills ad spend to you.",
    headline: "Meta ads that start conversations",
  },
  {
    slug: "google-sheets",
    name: "Google Sheets",
    category: "Productivity",
    blurb: "Send chatbot answers to a sheet, or teach the AI agent from one.",
    description:
      "Add a Google Sheets step to a chatbot flow or rule to append leads, form answers and order details to a spreadsheet, or use a sheet as a knowledge source for the AI agent.",
    capabilities: ["Append rows from chatbot flows and rules", "Map answers and contact fields to columns", "Use a sheet as AI knowledge"],
    color: "#0f9d58",
  },
  {
    slug: "google-calendar",
    name: "Google Calendar",
    category: "Productivity",
    blurb: "Bookings land in each staff member's calendar.",
    description:
      "Connect Google and pick a calendar for each staff member. Appointments from booking links are added to their calendar, and their busy times block their free slots.",
    capabilities: ["A calendar per staff member", "Busy times block booking slots", "Moved appointments move their events", "Calendar access checked before saving"],
    color: "#4285f4",
    requires: "A Google account with access to the calendars you choose.",
  },
  {
    slug: "openai",
    name: "OpenAI",
    category: "AI",
    blurb: "Run OmniConnect's AI on your own OpenAI key.",
    description:
      "Add your OpenAI key and choose the model for the AI agent, voice bots, Copilot, reply suggestions, flow editing and copywriting. Set monthly spending limits and see usage by feature.",
    capabilities: ["Model choice per feature", "Monthly token and cost limits", "Usage by day, feature and model"],
    color: "#10a37f",
    requires: "Your own OpenAI API key. OpenAI bills usage to you.",
  },
  {
    slug: "claude",
    name: "Claude",
    category: "AI",
    blurb: "Run OmniConnect's AI on your own Anthropic Claude key.",
    description:
      "Add your Anthropic key and use Claude for the AI agent, voice bots, Copilot, reply suggestions, flow editing and copywriting, with monthly spending limits.",
    capabilities: ["Model choice per feature", "Monthly token and cost limits", "Usage by day, feature and model"],
    color: "#c15f3c",
    requires: "Your own Anthropic API key. Anthropic bills usage to you.",
  },
  {
    slug: "gemini",
    name: "Gemini",
    category: "AI",
    blurb: "Run OmniConnect's AI on your own Google Gemini key.",
    description:
      "Add your Gemini key and use it for the AI agent, voice bots, Copilot, reply suggestions, flow editing and copywriting, with monthly spending limits.",
    capabilities: ["Model choice per feature", "Monthly token and cost limits", "Usage by day, feature and model"],
    color: "#1a73e8",
    requires: "Your own Google Gemini API key. Google bills usage to you.",
  },
  {
    slug: "webhooks",
    name: "Webhooks & REST API",
    category: "Developer",
    blurb: "Build anything with the OmniConnect API.",
    description:
      "Use the OmniConnect REST API to send messages and manage contacts, conversations, templates and campaigns, and subscribe webhooks to message and contact events. An API reference and request logs are built in.",
    capabilities: ["REST API with scoped API keys", "API keys limited to allowed IPs", "Webhook endpoints with delivery logs", "Webhook steps inside chatbot flows"],
    color: "#0c1d19",
    popular: true,
    headline: "Build on OmniConnect with the REST API and webhooks",
    setup: [
      ["Create an API key", "In OmniConnect, open API access and create a key with the scopes you need."],
      ["Call the API", "Send messages and manage contacts from your own systems."],
      ["Add webhooks", "Subscribe an endpoint to the events you care about."],
    ],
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
  "Instagram",
  "Messenger",
  "Telegram",
  "Shopify",
  "WooCommerce",
  "HubSpot",
  "Salesforce",
  "Zoho CRM",
  "Razorpay",
  "Twilio",
  "Exotel",
  "Google Calendar",
  "Meta Ads",
  "OpenAI",
  "Claude",
  "Gemini",
];

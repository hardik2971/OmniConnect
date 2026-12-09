/** Homepage copy that isn't derived from features/solutions/plans. */

/** Short, non-numeric product facts. Never invented metrics or customer counts. */
export const homeStats: { value: string; label: string }[] = [
  { value: "One inbox", label: "for every WhatsApp chat and call your team handles" },
  { value: "Official API", label: "built on Meta's WhatsApp Cloud API" },
  { value: "Every feature", label: "included in a single plan" },
  { value: "AI built in", label: "an agent that answers from your own content" },
];

/** The four stages of a customer conversation; this is a real sequence. */
export const journey = [
  {
    title: "Attract",
    body: "QR codes, click-to-chat links and keyword auto-replies turn a first message into a conversation instead of a form fill.",
    feature: "automation",
  },
  {
    title: "Engage",
    body: "A no-code flow or AI agent answers instantly, qualifies intent and captures what you need to know.",
    feature: "no-code-chatbots",
  },
  {
    title: "Convert",
    body: "Agents pick up hot leads in the shared inbox, call from the thread and collect payment in the chat.",
    feature: "team-inbox",
  },
  {
    title: "Retain",
    body: "Order updates, reminders and segmented campaigns keep customers coming back.",
    feature: "campaigns",
  },
];

/** What different teams typically use OmniConnect for. Generic, with no named customers or results. */
export const teamUseCases: { team: string; title: string; body: string }[] = [
  {
    team: "Sales teams",
    title: "One shared number instead of personal phones",
    body: "Leads are assigned to a rep or team, a chatbot replies after hours, and HubSpot stays in sync with the conversation.",
  },
  {
    team: "Support teams",
    title: "Repeat questions answered, the rest routed",
    body: "An AI agent answers from your knowledge base and hands complex chats to a person, with notes, tags and canned responses ready.",
  },
  {
    team: "Online stores",
    title: "Carts, orders and payments in the chat",
    body: "Shopify events trigger cart reminders and order updates, and payment links or UPI QR codes collect payment without leaving WhatsApp.",
  },
];

export const homeFaqs = [
  {
    q: "Do I need the WhatsApp Business API to use OmniConnect?",
    a: "Yes, and we set it up for you. Meta's Embedded Signup connects a new or existing number to the official WhatsApp Cloud API in a few minutes, with no setup fee.",
  },
  {
    q: "Can I use my current WhatsApp number?",
    a: "Yes. A number on the WhatsApp Business app can be migrated to the API. Chat history from the app doesn't transfer, but your number and display name do.",
  },
  {
    q: "How is OmniConnect priced?",
    a: "One plan with every feature: US$10.99 a month or US$109 a year (₹1,000 or ₹10,000 for businesses in India), with a 14-day free trial and no card required. Meta bills its per-message charges to your own WhatsApp Business Account, with no markup from us.",
  },
  {
    q: "Is my customer data secure?",
    a: "Data is encrypted in transit, access is controlled with granular roles, customer phone numbers can be masked from agents, and API access can be limited to allow-listed IPs.",
  },
];

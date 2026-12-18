/** Homepage copy that isn't derived from features/solutions/plans. */

/** Short, non-numeric product facts. Never invented metrics or customer counts. */
export const homeStats: { value: string; label: string }[] = [
  { value: "One inbox", label: "for WhatsApp, Instagram, Messenger, Telegram, SMS, email and website chat" },
  { value: "Official API", label: "built on Meta's WhatsApp Cloud API" },
  { value: "Every feature", label: "included in the Pro plan" },
  { value: "AI built in", label: "an agent and a Copilot, on our AI or your own keys" },
];

/** The four stages of a customer conversation; this is a real sequence. */
export const journey = [
  {
    title: "Attract",
    body: "Click-to-WhatsApp ads, Instagram comment replies, QR codes and booking links turn a first touch into a conversation.",
    feature: "ads-lead-generation",
  },
  {
    title: "Engage",
    body: "The AI agent or a no-code flow answers instantly, on any channel, and captures what you need to know.",
    feature: "whatsapp-chatbot",
  },
  {
    title: "Convert",
    body: "Your team picks up hot leads in the shared inbox, calls from the thread, moves the deal and collects payment in the chat.",
    feature: "team-inbox",
  },
  {
    title: "Retain",
    body: "Order updates, reminders and campaigns on WhatsApp, SMS or email keep customers coming back.",
    feature: "campaigns",
  },
];

/** What different teams typically use OmniConnect for. Generic, with no named customers or results. */
export const teamUseCases: { team: string; title: string; body: string }[] = [
  {
    team: "Sales teams",
    title: "One shared number instead of personal phones",
    body: "Leads from ads and forms are assigned to a rep, a chatbot replies after hours, deals move on a pipeline and HubSpot, Salesforce or Zoho CRM stay in sync.",
  },
  {
    team: "Support teams",
    title: "Repeat questions answered, the rest routed",
    body: "An AI agent answers from your knowledge base on chat and phone, and hands complex cases to the right person with notes, tags and quick replies ready.",
  },
  {
    team: "Online stores",
    title: "Carts, orders and payments in the chat",
    body: "Shopify and WooCommerce orders trigger updates and cart reminders, discount codes go out in a tap, and payment links or UPI QR codes collect payment.",
  },
];

export const homeFaqs = [
  {
    q: "Which channels does OmniConnect support?",
    a: "WhatsApp, Instagram DMs, Facebook Messenger, Telegram, SMS through Twilio or Exotel, email over IMAP and SMTP, and a chat button for your website. Phone lines from Twilio or Exotel add calls, phone menus and voice bots.",
  },
  {
    q: "Do I need the WhatsApp Business API?",
    a: "For WhatsApp, yes, and we set it up for you. Meta's Embedded Signup connects a new or existing number to the official WhatsApp Cloud API in a few minutes, with no setup fee.",
  },
  {
    q: "How is OmniConnect priced?",
    a: "The Pro plan includes every feature: US$10.99 a month or US$109 a year (₹1,000 or ₹10,000 for businesses in India), with a 14-day free trial and no card required. Meta, Twilio and Exotel bill their own charges to your accounts, with no markup from us.",
  },
  {
    q: "Is my customer data secure?",
    a: "Data is encrypted in transit, access is controlled with roles and channel access per teammate, sign-in can be protected with a second step, customer numbers can be masked from agents, and API keys can be limited to allowed IPs.",
  },
];

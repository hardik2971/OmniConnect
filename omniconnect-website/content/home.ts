/** Homepage copy that isn't derived from features/solutions/plans. */

export const homeStats = [
  { value: 3000, suffix: "+", label: "businesses run their WhatsApp on OmniConnect" },
  { value: 120, suffix: "M", label: "messages delivered in the last twelve months" },
  { value: 94, suffix: "%", label: "average broadcast open rate" },
  { value: 68, suffix: "%", label: "of support chats resolved by AI" },
];

/** The four stages of a customer conversation; this is a real sequence. */
export const journey = [
  {
    title: "Attract",
    body: "Click-to-WhatsApp ads, Instagram comments, QR codes and website widgets start conversations instead of form fills.",
    feature: "click-to-whatsapp-ads",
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

export const testimonials = [
  {
    quote: "We replaced three tools and two personal phones with OmniConnect. Every lead is assigned in seconds and nothing slips through at night anymore.",
    name: "Rohan Mehta",
    role: "VP Sales, Northwind Realty",
  },
  {
    quote: "Two-thirds of our chats are answered by the AI agent, and the ones it passes on come with a summary. Our pharmacists finally have time for patients.",
    name: "Farah Siddiqui",
    role: "CX Lead, Bloom Pharmacy",
  },
  {
    quote: "Cart recovery on WhatsApp brings back nearly one in five abandoned checkouts. Email never got close.",
    name: "Kabir Anand",
    role: "Founder, Loomcraft",
  },
];

export const homeFaqs = [
  {
    q: "Do I need the WhatsApp Business API to use OmniConnect?",
    a: "Yes, and we set it up for you. Our embedded signup connects a new or existing number to the official API in about ten minutes, with no setup fee.",
  },
  {
    q: "Can I use my current WhatsApp number?",
    a: "Yes. A number on the WhatsApp Business app can be migrated to the API. Chat history from the app doesn't transfer, but your number and display name do.",
  },
  {
    q: "How is OmniConnect priced?",
    a: "Plans start at ₹1,999 a month. Meta's per-message charges are passed through at cost with no markup. Every plan has a 14-day free trial.",
  },
  {
    q: "Is my customer data secure?",
    a: "Data is encrypted in transit and at rest, hosted in India by default, and protected with role-based access, audit logs and optional SSO.",
  },
];

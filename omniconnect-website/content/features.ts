import type { LucideIcon } from "lucide-react";
import {
  Inbox,
  Send,
  Bot,
  Workflow,
  Code2,
  PhoneCall,
  Zap,
  CreditCard,
  BarChart3,
  UserCheck,
  Tags,
  Timer,
  StickyNote,
  Users,
  CalendarClock,
  Filter,
  RefreshCcw,
  GitBranch,
  Webhook,
  ShieldCheck,
  BadgeCheck,
  Gauge,
  PhoneIncoming,
  Route,
  Megaphone,
  MessageCircle,
  ShoppingBag,
  Receipt,
  BookOpenCheck,
  Languages,
  Globe,
} from "lucide-react";

export type FeatureVisual =
  | "inbox"
  | "campaign"
  | "ai-agent"
  | "flow"
  | "api"
  | "calling"
  | "automation"
  | "commerce"
  | "analytics";

export type FeatureDetail = {
  slug: string;
  name: string;
  icon: LucideIcon;
  /** One-line card description used on indexes and menus. */
  blurb: string;
  metaTitle: string;
  metaDescription: string;
  title: string;
  subtitle: string;
  visual: FeatureVisual;
  /** Short, non-numeric capability highlights shown under the hero. Never invented metrics. */
  stats: { value: string; label: string }[];
  highlights: { title: string; body: string; icon: LucideIcon }[];
  /** A real sequence: how a team gets from zero to live. */
  steps: { title: string; body: string }[];
  benefits: string[];
  faqs: { q: string; a: string }[];
  related: string[];
};

export const features: FeatureDetail[] = [
  {
    slug: "team-inbox",
    name: "Team Inbox",
    icon: Inbox,
    blurb: "One shared WhatsApp inbox for chats and calls, with assignment, notes, tags and roles.",
    metaTitle: "WhatsApp Team Inbox for sales and support",
    metaDescription:
      "Give your whole team one WhatsApp number. Auto-assign chats, track first response times, leave private notes and see full customer context in OmniConnect's shared inbox.",
    title: "One WhatsApp number. Your whole team behind it.",
    subtitle:
      "Every conversation lands in a shared inbox where it is routed to the right person, answered with full context, and never lost when someone logs off.",
    visual: "inbox",
    stats: [
      { value: "One number", label: "shared by your whole team" },
      { value: "Clear owners", label: "every chat assigned to an agent or team" },
      { value: "Full context", label: "notes, tags and history beside every chat" },
    ],
    highlights: [
      { title: "Smart assignment", body: "Round-robin, load-based or rule-based routing by language, tag or campaign source.", icon: UserCheck },
      { title: "Business hours and away replies", body: "Set working hours and send an automatic away message when the team is offline.", icon: Timer },
      { title: "Private notes and mentions", body: "Discuss a customer with a teammate inside the thread, without the customer ever seeing it.", icon: StickyNote },
      { title: "Tags and filters", body: "Tag chats as hot lead, refund or VIP and filter the inbox by tag, status or assignee.", icon: Tags },
      { title: "Customer context", body: "Orders, past campaigns and CRM fields sit beside the chat, so nobody asks twice.", icon: Users },
      { title: "Phone-number masking", body: "Hide customer numbers from agents who don't need them, with granular roles for everything else.", icon: ShieldCheck },
    ],
    steps: [
      { title: "Connect your number", body: "Link your WhatsApp Business API number in a guided, ten-minute setup." },
      { title: "Invite your team", body: "Add agents, set roles and choose how new chats are distributed." },
      { title: "Set your hours", body: "Define working hours, the away message customers see and your canned responses." },
    ],
    benefits: [
      "Unlimited conversations on a single verified number",
      "Clear ownership: every chat is assigned to one agent or team",
      "Canned replies with variables and quick media",
      "Automatic away replies outside business hours",
      "Agent and team reports on first response time and resolution time",
    ],
    faqs: [
      { q: "Can several agents use one WhatsApp number at the same time?", a: "Yes. The WhatsApp Business API supports concurrent access, and OmniConnect routes each conversation to an owner so replies never overlap." },
      { q: "Do WhatsApp calls appear in the same inbox?", a: "Yes. WhatsApp Business calls ring in the browser and are logged on the same conversation as the chat, so the whole history sits in one thread." },
      { q: "Can I restrict what agents can see?", a: "Roles control which teams, labels and contact fields each person can access. Admins can also mask phone numbers." },
    ],
    related: ["whatsapp-chatbot", "whatsapp-business-calling", "automation"],
  },
  {
    slug: "campaigns",
    name: "Campaigns",
    icon: Send,
    blurb: "Broadcast approved templates to segments, personalise every message and track delivery, reads and clicks.",
    metaTitle: "WhatsApp broadcast campaigns with high delivery",
    metaDescription:
      "Send personalised WhatsApp broadcasts to precise segments. Schedule sends, retry failed messages and track delivery, reads and replies for every campaign with OmniConnect.",
    title: "Broadcasts people actually open, read and reply to.",
    subtitle:
      "Send approved WhatsApp templates to the right segment at the right time, personalised for every contact, and see exactly how each campaign was delivered, read and clicked.",
    visual: "campaign",
    stats: [
      { value: "Approved templates", label: "sent to the segments you choose" },
      { value: "Clear reporting", label: "sent, delivered and read status per campaign" },
      { value: "Replies handled", label: "answers land straight in the team inbox" },
    ],
    highlights: [
      { title: "Segments that update themselves", body: "Build audiences from tags and contact attributes. They are re-counted before every send.", icon: Filter },
      { title: "Rich templates", body: "Images, video, documents, quick-reply and call-to-action buttons, with a live preview.", icon: Megaphone },
      { title: "Scheduling", body: "Send now or queue a campaign for later, and unschedule it if plans change.", icon: CalendarClock },
      { title: "Drip campaigns", body: "Enrol an audience into a timed series of approved templates instead of a single blast.", icon: RefreshCcw },
      { title: "Delivery and click reports", body: "Sent, delivered, read, failed and link clicks for every campaign, with a per-recipient list.", icon: BarChart3 },
      { title: "Quality guardrails", body: "Opted-out, blocked and invalid numbers are skipped automatically to protect your number's quality rating.", icon: ShieldCheck },
    ],
    steps: [
      { title: "Pick an audience", body: "Choose all opted-in contacts, a contact list, tags or a saved segment." },
      { title: "Compose the message", body: "Select an approved template and map variables to contact fields." },
      { title: "Send or schedule", body: "Launch now or schedule it for later." },
    ],
    benefits: [
      "Template submission and approval tracking inside OmniConnect",
      "Personalisation with any contact attribute",
      "Automatic retries for messages that fail to send",
      "Delivered, read, clicked and replied metrics per campaign",
      "Replies flow straight into the team inbox",
    ],
    faqs: [
      { q: "Do I need customers' permission to message them?", a: "Yes. WhatsApp requires opt-in for business-initiated messages. OmniConnect stores opt-in source and handles opt-outs automatically." },
      { q: "How many messages can I send per day?", a: "Meta sets messaging limits per number, starting at 1,000 unique contacts a day and rising as your quality stays high. We show your current tier in the dashboard." },
      { q: "Are Meta conversation charges included?", a: "Meta charges per template message by category and country. These pass through at cost and are shown separately from your OmniConnect plan." },
    ],
    related: ["no-code-chatbots", "automation", "analytics"],
  },
  {
    slug: "whatsapp-chatbot",
    name: "WhatsApp Chatbot",
    icon: Bot,
    blurb: "An AI agent trained on your catalogue, policies and FAQs that answers like your best rep.",
    metaTitle: "AI WhatsApp chatbot trained on your business",
    metaDescription:
      "Launch an AI WhatsApp chatbot that learns from your website, documents and catalogue, answers in your customers' language and hands off to a human with full context.",
    title: "An AI agent that knows your business and knows when to hand off.",
    subtitle:
      "Train OmniConnect AI on your website, help docs and product catalogue. It answers questions, recommends products and captures leads, then passes complex chats to your team.",
    visual: "ai-agent",
    stats: [
      { value: "Instant answers", label: "grounded in your own knowledge base" },
      { value: "Always on", label: "coverage without a night shift" },
      { value: "Human handoff", label: "when a person is the better answer" },
    ],
    highlights: [
      { title: "Learns from your content", body: "Point it at URLs, PDFs and your catalogue. It stays grounded in what you've given it.", icon: BookOpenCheck },
      { title: "Speaks your customers' language", body: "Understands Hinglish, regional languages and voice notes, and replies in kind.", icon: Languages },
      { title: "Your choice of model", body: "Run the agent on Gemini, OpenAI or Claude, and draft campaign copy with the AI copywriter.", icon: Zap },
      { title: "Graceful handoff", body: "Escalates to a human on low confidence or on request, with a summary of the chat so far.", icon: UserCheck },
    ],
    steps: [
      { title: "Add your knowledge", body: "Upload documents, add URLs and sync your product catalogue." },
      { title: "Set the guardrails", body: "Choose tone, topics to avoid and when to escalate to a person." },
      { title: "Test and go live", body: "Chat with the agent in preview, then switch it on for your number." },
    ],
    benefits: [
      "Answers grounded in your own knowledge base",
      "Works alongside no-code flows for structured journeys",
      "Conversation summaries for every handoff",
    ],
    faqs: [
      { q: "Will the AI make things up?", a: "Answers are grounded in the sources you provide. If confidence is low, the agent says so and hands the chat to a person instead of guessing." },
      { q: "Can I combine AI with fixed flows?", a: "Yes. Use flows for structured steps like collecting an address, and let the AI handle open-ended questions in between." },
      { q: "Is my data used to train public models?", a: "No. Your content is used only to answer your customers and is never used to train shared models." },
    ],
    related: ["no-code-chatbots", "team-inbox", "automation"],
  },
  {
    slug: "no-code-chatbots",
    name: "No-code Chatbots",
    icon: Workflow,
    blurb: "Design conversation flows on a visual canvas with buttons, lists, conditions and API calls.",
    metaTitle: "No-code WhatsApp chatbot builder",
    metaDescription:
      "Build WhatsApp chatbots on a drag-and-drop canvas. Buttons, list menus, WhatsApp Flows forms, conditions, API calls and human handoff, with no code.",
    title: "Draw the conversation. OmniConnect runs it.",
    subtitle:
      "Lay out lead capture, order tracking or appointment booking as blocks on a canvas. Connect them with conditions and API calls, and publish without a developer.",
    visual: "flow",
    stats: [
      { value: "Visual canvas", label: "drag, drop and connect blocks" },
      { value: "Templates", label: "for leads, bookings and orders" },
      { value: "No code", label: "needed to build or publish" },
    ],
    highlights: [
      { title: "Visual canvas", body: "Drag blocks for messages, questions, buttons, lists and media. See the whole journey at once.", icon: Workflow },
      { title: "Conditions and branching", body: "Route by answer, tag, time of day or any contact attribute.", icon: GitBranch },
      { title: "WhatsApp Flows forms", body: "Collect structured details in native in-chat forms instead of message-by-message questions.", icon: BookOpenCheck },
      { title: "API and webhook blocks", body: "Fetch an order status or push a lead to your CRM mid-conversation.", icon: Webhook },
    ],
    steps: [
      { title: "Start from a template", body: "Pick lead capture, FAQ, booking or order tracking, or start blank." },
      { title: "Shape the flow", body: "Edit copy, add branches and connect the tools you already use." },
      { title: "Choose a trigger", body: "Run it on a keyword, a QR scan, a click-to-chat link or a campaign reply." },
    ],
    benefits: [
      "Save as a draft and go live only when the flow is complete",
      "Test mode on your own phone before publishing",
      "Run counts for every chatbot: triggered, steps finished and completed",
      "Hand off to a human or an AI agent at any step",
    ],
    faqs: [
      { q: "Do I need a developer to build flows?", a: "No. Everything is drag and drop. Developers can optionally add API blocks for custom lookups." },
      { q: "Can a flow send data to my other tools?", a: "Yes. Webhook blocks call your own endpoints mid-conversation, and Google Sheets blocks append answers to a spreadsheet without any code." },
      { q: "What triggers a flow?", a: "Keywords, QR codes, click-to-chat links, campaign replies or a manual start from the inbox." },
    ],
    related: ["whatsapp-chatbot", "automation", "campaigns"],
  },
  {
    slug: "whatsapp-business-api",
    name: "WhatsApp Business API",
    icon: Code2,
    blurb: "Official API access in minutes, green-tick guidance and a developer-friendly REST API.",
    metaTitle: "Official WhatsApp Business API access",
    metaDescription:
      "Get official WhatsApp Business API access through OmniConnect's embedded signup. Green-tick verification help, higher messaging limits and a REST API with webhooks.",
    title: "Official WhatsApp Business API, live the same afternoon.",
    subtitle:
      "Use Meta's embedded signup to connect a number in minutes. We guide display-name approval and green-tick applications, then give you a clean REST API and webhooks.",
    visual: "api",
    stats: [
      { value: "Embedded signup", label: "connect a number without leaving OmniConnect" },
      { value: "REST API", label: "with access tokens and webhooks" },
      { value: "No setup fee", label: "and no markup on Meta charges" },
    ],
    highlights: [
      { title: "Embedded signup", body: "Create or link your Meta Business account and number without leaving OmniConnect.", icon: BadgeCheck },
      { title: "Green-tick guidance", body: "We help you prepare an Official Business Account application with the right evidence.", icon: ShieldCheck },
      { title: "REST API and webhooks", body: "Send messages, manage contacts and receive events with clear, versioned endpoints.", icon: Webhook },
      { title: "Throughput that scales", body: "Queueing and retries keep large sends flowing within Meta's limits.", icon: Gauge },
    ],
    steps: [
      { title: "Sign up to OmniConnect", body: "Create your workspace and start the embedded signup." },
      { title: "Verify your number", body: "Confirm ownership with an OTP and set your display name." },
      { title: "Start messaging", body: "Send from the inbox, campaigns, flows or your own code via the API." },
    ],
    benefits: [
      "No setup fee and no markup on Meta conversation charges",
      "Multiple numbers per workspace for brands or regions",
      "API keys scoped by permission",
      "Sandbox number for development",
    ],
    faqs: [
      { q: "What is the difference between the WhatsApp Business app and the API?", a: "The app is built for one phone. The API supports many agents, automation, broadcasts and integrations on one number, which is what OmniConnect is built on." },
      { q: "Can I keep my existing number?", a: "Yes. You can migrate a number currently used on the WhatsApp Business app, though its app chat history doesn't transfer." },
      { q: "How do I get the green tick?", a: "Meta grants Official Business Account status to notable brands. We help you assemble press coverage and verification details for the application." },
    ],
    related: ["team-inbox", "campaigns", "automation"],
  },
  {
    slug: "whatsapp-business-calling",
    name: "WhatsApp Business Calling",
    icon: PhoneCall,
    blurb: "Take and place WhatsApp voice calls in the browser, with routing and call logs.",
    metaTitle: "WhatsApp Business Calling for teams",
    metaDescription:
      "Answer and place WhatsApp voice calls from OmniConnect. Route calls to available agents, add call buttons to messages, and keep calls and chats in one timeline.",
    title: "When a chat needs a voice, call from the same thread.",
    subtitle:
      "Customers tap call on your WhatsApp profile or a message button. The call rings in the OmniConnect inbox, is routed to an available agent and is logged against the conversation.",
    visual: "calling",
    stats: [
      { value: "Free to call", label: "customers call you over WhatsApp" },
      { value: "One timeline", label: "for calls and chats" },
      { value: "In the browser", label: "no desk phone needed" },
    ],
    highlights: [
      { title: "Inbound routing", body: "Incoming calls ring every available agent, and each agent can switch off availability when they're away.", icon: PhoneIncoming },
      { title: "Call buttons in messages", body: "Add a voice-call button to templates so customers can reach you in one tap.", icon: MessageCircle },
      { title: "Call analytics", body: "See call volume, answered and missed calls alongside your inbox reports.", icon: BarChart3 },
      { title: "Calls in the conversation", body: "Each call is logged in the customer's WhatsApp conversation, so the team sees the full history.", icon: Route },
    ],
    steps: [
      { title: "Enable calling", body: "Turn on calling for your number in OmniConnect settings." },
      { title: "Set routing rules", body: "Pick which teams take calls and when." },
      { title: "Add call buttons", body: "Place call prompts in templates, flows and your profile." },
    ],
    benefits: [
      "Calls appear in the same customer timeline as chats",
      "Missed-call follow-up message sent automatically",
      "Call volume and answer-rate reporting",
      "Works in the browser, no desk phone needed",
    ],
    faqs: [
      { q: "Do customers pay for the call?", a: "No. Calls run over WhatsApp's data connection, so customers call you at no telephone cost." },
      { q: "Can agents make outbound calls?", a: "Yes, once a customer has granted call permission in the chat, as required by WhatsApp's policies." },
      { q: "Is calling available in every country?", a: "Availability follows Meta's rollout of WhatsApp Business Calling. We show what is enabled for your number in settings." },
    ],
    related: ["team-inbox", "whatsapp-business-api", "analytics"],
  },
  {
    slug: "automation",
    name: "Automation & Workflows",
    icon: Zap,
    blurb: "Keyword auto-replies, sequences and drips, and messages triggered by store and CRM events.",
    metaTitle: "WhatsApp automation and workflows",
    metaDescription:
      "Automate WhatsApp messages for abandoned carts, order updates, payment reminders and follow-ups. Trigger workflows from Shopify, HubSpot, forms and webhooks.",
    title: "The follow-ups you meant to send, sent on time, every time.",
    subtitle:
      "Workflows listen for events in your store, CRM or forms and send the right WhatsApp message, update a field or assign a chat, without anyone remembering to do it.",
    visual: "automation",
    stats: [
      { value: "Event triggers", label: "from your store, CRM and webhooks" },
      { value: "Drips and sequences", label: "follow-ups that go out on time" },
      { value: "Automation rules", label: "that tag, assign and reply for you" },
    ],
    highlights: [
      { title: "Event triggers", body: "Order placed, cart abandoned, deal stage changed, form submitted or webhook received.", icon: Zap },
      { title: "Delays and conditions", body: "Wait an hour, check if they've paid, then decide what to send.", icon: GitBranch },
      { title: "Actions beyond messages", body: "Tag, assign, update CRM fields or call your own endpoint.", icon: Webhook },
      { title: "Keyword auto-replies and sequences", body: "Answer common keywords instantly and enrol contacts in timed drip sequences.", icon: BookOpenCheck },
    ],
    steps: [
      { title: "Choose a trigger", body: "Pick an event from a connected app or a webhook." },
      { title: "Add steps", body: "Combine waits, conditions, messages and actions." },
      { title: "Turn it on", body: "Monitor runs and errors from the workflow log." },
    ],
    benefits: [
      "Abandoned cart and COD-to-prepaid recipes",
      "Retry and error alerts for every run",
      "Per-workflow conversion reporting",
      "Quiet hours so customers aren't messaged at night",
    ],
    faqs: [
      { q: "Which apps can trigger workflows?", a: "Shopify order and checkout events, HubSpot workflows, Razorpay and Creem payment updates, and your own systems through the public REST API." },
      { q: "Do workflows use template messages?", a: "Messages outside the 24-hour service window must use approved templates. OmniConnect picks the right type automatically." },
    ],
    related: ["campaigns", "commerce-payments", "no-code-chatbots"],
  },
  {
    slug: "commerce-payments",
    name: "Commerce & Payments",
    icon: CreditCard,
    blurb: "Share catalogues, take orders and collect UPI or card payments inside the chat.",
    metaTitle: "WhatsApp commerce and in-chat payments",
    metaDescription:
      "Sell on WhatsApp with catalogues, carts and in-chat payments via Razorpay, UPI and Creem. Send order updates and confirm COD orders automatically.",
    title: "Browse, cart and pay without leaving WhatsApp.",
    subtitle:
      "Sync your catalogue, let customers build a cart in chat and collect payment through Razorpay, UPI or Creem. Order confirmations and shipping updates follow automatically.",
    visual: "commerce",
    stats: [
      { value: "Catalogue and orders", label: "managed next to your chats" },
      { value: "Payment links", label: "via Razorpay or Creem, sent in the chat" },
      { value: "UPI QR codes", label: "customers scan to pay with any UPI app" },
    ],
    highlights: [
      { title: "WhatsApp catalogue", body: "Show products from your Meta catalogue as single- and multi-product messages.", icon: ShoppingBag },
      { title: "In-chat payments", body: "Send payment requests via Razorpay (including UPI) or Creem, from the inbox or a chatbot step.", icon: CreditCard },
      { title: "Order updates", body: "Confirmation, dispatch and delivery messages triggered by your store.", icon: Receipt },
      { title: "COD confirmation", body: "Confirm cash-on-delivery orders and offer a prepaid discount.", icon: RefreshCcw },
    ],
    steps: [
      { title: "Connect your catalogue", body: "Link your Meta catalogue, and Shopify if you sell there, for products and orders." },
      { title: "Connect payments", body: "Add your Razorpay or Creem account for in-chat payment requests." },
      { title: "Switch on recipes", body: "Enable order updates, cart recovery and COD confirmation." },
    ],
    benefits: [
      "Multi-product messages and single-product cards",
      "Payment status written back to the order",
      "Reorder reminders based on purchase history",
    ],
    faqs: [
      { q: "Which payment providers are supported?", a: "Razorpay, including UPI, and Creem are built in. Both can collect payment from the inbox or as a step in a chatbot flow." },
      { q: "Do I need a Shopify store?", a: "No. You can manage a catalogue directly in Meta Commerce Manager and sync it to OmniConnect." },
    ],
    related: ["automation", "campaigns", "whatsapp-chatbot"],
  },
  {
    slug: "analytics",
    name: "Analytics & Reports",
    icon: BarChart3,
    blurb: "Inbox, team and call analytics with campaign reports and scheduled e-mails.",
    metaTitle: "WhatsApp analytics and reporting",
    metaDescription:
      "Measure WhatsApp response and resolution times by agent and team, call volumes and campaign delivery in OmniConnect's reports, with CSV exports and scheduled e-mails.",
    title: "See how every conversation is handled.",
    subtitle:
      "Reports show conversation volumes, first response and resolution time by agent and team, WhatsApp call activity and campaign delivery, with exports when you need them.",
    visual: "analytics",
    stats: [
      { value: "Inbox reports", label: "first response and resolution time by agent and team" },
      { value: "Campaign metrics", label: "for every broadcast you send" },
      { value: "Scheduled reports", label: "emailed to your team" },
    ],
    highlights: [
      { title: "Campaign reports", body: "Sent, delivered, read, failed and link clicks for every campaign.", icon: BarChart3 },
      { title: "Team performance", body: "Average first response time and resolution time by agent and team.", icon: Users },
      { title: "Chatbot activity", body: "Run counts for every chatbot and automation rule.", icon: Bot },
      { title: "Meta charges", body: "Dated Meta conversation charges in billing, so finance sees no surprises.", icon: Globe },
    ],
    steps: [
      { title: "Pick a report", body: "Open inbox or WhatsApp call analytics." },
      { title: "Filter", body: "Narrow by date range, operator, team or agent." },
      { title: "Share and schedule", body: "Export a CSV or e-mail a scheduled report to your team." },
    ],
    benefits: ["Scheduled email reports", "Inbox and call analytics", "Role-based dashboard access"],
    faqs: [
      { q: "Can I build custom reports?", a: "You can filter inbox and call reports by date range, operator, team or agent, export them as CSV and e-mail them to your team on a schedule." },
    ],
    related: ["campaigns", "team-inbox", "automation"],
  },
];

export const getFeature = (slug: string) => features.find((f) => f.slug === slug);
export const featureSlugs = features.map((f) => f.slug);

/** Slugs with their own route folder; the dynamic [slug] route serves the rest. */
export const dedicatedFeatureSlugs = [
  "team-inbox",
  "campaigns",
  "whatsapp-chatbot",
  "no-code-chatbots",
  "whatsapp-business-api",
  "whatsapp-business-calling",
];

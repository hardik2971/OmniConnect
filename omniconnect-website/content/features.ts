import type { LucideIcon } from "lucide-react";
import {
  Inbox,
  Send,
  Bot,
  Workflow,
  Code2,
  PhoneCall,
  MousePointerClick,
  Camera,
  Zap,
  CreditCard,
  BarChart3,
  UserCheck,
  Tags,
  Timer,
  StickyNote,
  Smartphone,
  Users,
  CalendarClock,
  Filter,
  RefreshCcw,
  Sparkles,
  GitBranch,
  Webhook,
  ShieldCheck,
  BadgeCheck,
  Gauge,
  PhoneIncoming,
  Mic,
  Route,
  Target,
  Megaphone,
  MessageCircle,
  AtSign,
  ShoppingBag,
  Receipt,
  Repeat,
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
  | "ctwa"
  | "instagram"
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
  stats: { value: number; suffix?: string; prefix?: string; label: string }[];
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
    blurb: "One shared inbox for WhatsApp, Instagram and calls, with assignment, SLAs and notes.",
    metaTitle: "WhatsApp Team Inbox for sales and support",
    metaDescription:
      "Give your whole team one WhatsApp number. Auto-assign chats, track first-response SLAs, leave private notes and see full customer context in OmniConnect's shared inbox.",
    title: "One WhatsApp number. Your whole team behind it.",
    subtitle:
      "Every conversation lands in a shared inbox where it is routed to the right person, answered against an SLA, and never lost when someone logs off.",
    visual: "inbox",
    stats: [
      { value: 3, suffix: "x", label: "faster first response" },
      { value: 41, suffix: "%", label: "fewer chats left unanswered" },
      { value: 200, suffix: "+", label: "agents on one number" },
    ],
    highlights: [
      { title: "Smart assignment", body: "Round-robin, load-based or rule-based routing by language, tag or campaign source.", icon: UserCheck },
      { title: "SLA timers", body: "See which chats are about to breach first-response targets and nudge the owner automatically.", icon: Timer },
      { title: "Private notes and mentions", body: "Discuss a customer with a teammate inside the thread, without the customer ever seeing it.", icon: StickyNote },
      { title: "Labels and saved views", body: "Tag chats as hot lead, refund or VIP and build views your team opens every morning.", icon: Tags },
      { title: "Customer context", body: "Orders, past campaigns and CRM fields sit beside the chat, so nobody asks twice.", icon: Users },
      { title: "Mobile apps", body: "Reply, assign and close from Android and iOS with the same permissions as the web inbox.", icon: Smartphone },
    ],
    steps: [
      { title: "Connect your number", body: "Link your WhatsApp Business API number in a guided, ten-minute setup." },
      { title: "Invite your team", body: "Add agents, set roles and choose how new chats are distributed." },
      { title: "Set your SLAs", body: "Define response targets, working hours and the away message customers see." },
    ],
    benefits: [
      "Unlimited conversations on a single verified number",
      "Collision detection so two agents never answer the same chat",
      "Canned replies with variables and quick media",
      "CSAT surveys sent automatically when a chat is closed",
      "Agent performance reports by response time and resolution",
    ],
    faqs: [
      { q: "Can several agents use one WhatsApp number at the same time?", a: "Yes. The WhatsApp Business API supports concurrent access, and OmniConnect routes each conversation to an owner so replies never overlap." },
      { q: "Do Instagram DMs appear in the same inbox?", a: "Yes. Connect an Instagram professional account and its DMs and comment replies appear next to WhatsApp chats, with the same assignment rules." },
      { q: "Can I restrict what agents can see?", a: "Roles control which teams, labels and contact fields each person can access. Admins can also mask phone numbers." },
    ],
    related: ["whatsapp-chatbot", "whatsapp-business-calling", "automation"],
  },
  {
    slug: "campaigns",
    name: "Campaigns",
    icon: Send,
    blurb: "Broadcast approved templates to segments, personalise every message and track revenue.",
    metaTitle: "WhatsApp broadcast campaigns with high delivery",
    metaDescription:
      "Send personalised WhatsApp broadcasts to precise segments. Schedule, A/B test, retarget non-readers and attribute revenue to every campaign with OmniConnect.",
    title: "Broadcasts people actually open, read and reply to.",
    subtitle:
      "Send approved WhatsApp templates to the right segment at the right time, personalised down to the product, and see exactly what each campaign earned.",
    visual: "campaign",
    stats: [
      { value: 94, suffix: "%", label: "average open rate" },
      { value: 38, suffix: "%", label: "average click-through" },
      { value: 6, suffix: "x", label: "return on campaign spend" },
    ],
    highlights: [
      { title: "Segments that update themselves", body: "Build audiences from tags, attributes, purchase history or chat activity. They refresh before every send.", icon: Filter },
      { title: "Rich templates", body: "Images, video, documents, carousels, quick-reply and call-to-action buttons, with a live preview.", icon: Megaphone },
      { title: "Scheduling and time zones", body: "Queue campaigns ahead and deliver at each contact's local time.", icon: CalendarClock },
      { title: "Retarget non-readers", body: "Automatically follow up with contacts who didn't read or click the first message.", icon: RefreshCcw },
      { title: "Revenue attribution", body: "Connect your store and see orders and revenue tied back to each broadcast.", icon: BarChart3 },
      { title: "Quality guardrails", body: "Frequency caps and opt-out handling protect your number's quality rating.", icon: ShieldCheck },
    ],
    steps: [
      { title: "Pick an audience", body: "Choose a saved segment or import a CSV with opted-in contacts." },
      { title: "Compose the message", body: "Select an approved template and map variables to contact fields." },
      { title: "Send or schedule", body: "Launch now, schedule for later, or split-test two versions first." },
    ],
    benefits: [
      "Template submission and approval tracking inside OmniConnect",
      "Personalisation with any contact attribute",
      "A/B testing on copy, media and send time",
      "Delivered, read, clicked and replied metrics per campaign",
      "Replies flow straight into the team inbox",
    ],
    faqs: [
      { q: "Do I need customers' permission to message them?", a: "Yes. WhatsApp requires opt-in for business-initiated messages. OmniConnect stores opt-in source and handles opt-outs automatically." },
      { q: "How many messages can I send per day?", a: "Meta sets messaging limits per number, starting at 1,000 unique contacts a day and rising as your quality stays high. We show your current tier in the dashboard." },
      { q: "Are Meta conversation charges included?", a: "Meta charges per template message by category and country. These pass through at cost and are shown separately from your OmniConnect plan." },
    ],
    related: ["click-to-whatsapp-ads", "automation", "analytics"],
  },
  {
    slug: "whatsapp-chatbot",
    name: "WhatsApp Chatbot",
    icon: Bot,
    blurb: "An AI agent trained on your catalogue, policies and FAQs that answers like your best rep.",
    metaTitle: "AI WhatsApp chatbot trained on your business",
    metaDescription:
      "Launch an AI WhatsApp chatbot that learns from your website, documents and catalogue, answers in 40+ languages and hands off to a human with full context.",
    title: "An AI agent that knows your business and knows when to hand off.",
    subtitle:
      "Train OmniConnect AI on your website, help docs and product catalogue. It answers questions, recommends products and books appointments, then passes complex chats to your team.",
    visual: "ai-agent",
    stats: [
      { value: 68, suffix: "%", label: "of queries resolved without an agent" },
      { value: 40, suffix: "+", label: "languages understood" },
      { value: 24, suffix: "/7", label: "coverage, no night shift" },
    ],
    highlights: [
      { title: "Learns from your content", body: "Point it at URLs, PDFs and your catalogue. It stays grounded in what you've given it.", icon: BookOpenCheck },
      { title: "Speaks your customers' language", body: "Understands Hinglish, regional languages and voice notes, and replies in kind.", icon: Languages },
      { title: "Takes actions", body: "Look up an order, create a lead or book a slot through your connected tools.", icon: Zap },
      { title: "Graceful handoff", body: "Escalates to a human on low confidence or on request, with a summary of the chat so far.", icon: UserCheck },
    ],
    steps: [
      { title: "Add your knowledge", body: "Upload documents, add URLs and sync your product catalogue." },
      { title: "Set the guardrails", body: "Choose tone, topics to avoid and when to escalate to a person." },
      { title: "Test and go live", body: "Chat with the agent in preview, then switch it on for your number." },
    ],
    benefits: [
      "Answers grounded in your own sources, with citations for reviewers",
      "Works alongside no-code flows for structured journeys",
      "Conversation summaries for every handoff",
      "Weekly report of unanswered questions to improve coverage",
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
      { value: 15, suffix: " min", label: "to publish a first flow" },
      { value: 30, suffix: "+", label: "ready-made templates" },
      { value: 0, label: "lines of code required" },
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
      { title: "Choose a trigger", body: "Run it on a keyword, an ad click, a QR scan or a campaign reply." },
    ],
    benefits: [
      "Versioning with one-click rollback",
      "Test mode on your own phone before publishing",
      "Drop-off analytics for every block",
      "Hand off to a human or an AI agent at any step",
    ],
    faqs: [
      { q: "Do I need a developer to build flows?", a: "No. Everything is drag and drop. Developers can optionally add API blocks for custom lookups." },
      { q: "Can a flow run on Instagram too?", a: "Yes. Most blocks work on Instagram DMs, so one flow can serve both channels." },
      { q: "What triggers a flow?", a: "Keywords, ad clicks, QR codes, website widget chats, campaign replies, webhooks or a manual start from the inbox." },
    ],
    related: ["whatsapp-chatbot", "automation", "click-to-whatsapp-ads"],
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
      { value: 10, suffix: " min", label: "typical setup time" },
      { value: 99.95, suffix: "%", label: "API uptime target" },
      { value: 0, prefix: "₹", label: "setup fee" },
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
    blurb: "Take and place WhatsApp voice calls from the inbox, with routing, recording and call logs.",
    metaTitle: "WhatsApp Business Calling for teams",
    metaDescription:
      "Answer and place WhatsApp voice calls from OmniConnect. Route calls to available agents, add call buttons to messages, and keep calls and chats in one timeline.",
    title: "When a chat needs a voice, call from the same thread.",
    subtitle:
      "Customers tap call on your WhatsApp profile or a message button. The call rings in the OmniConnect inbox, is routed to an available agent and is logged against the conversation.",
    visual: "calling",
    stats: [
      { value: 0, prefix: "₹", label: "for customers to call you" },
      { value: 52, suffix: "%", label: "fewer missed callbacks" },
      { value: 1, label: "timeline for calls and chats" },
    ],
    highlights: [
      { title: "Inbound routing", body: "Ring the assigned agent first, then fall back to the team on no answer.", icon: PhoneIncoming },
      { title: "Call buttons in messages", body: "Add a voice-call button to templates so customers can reach you in one tap.", icon: MessageCircle },
      { title: "Recording and notes", body: "Record calls where permitted and add notes right after hanging up.", icon: Mic },
      { title: "Business hours and IVR-lite", body: "Send callers to a menu or an away message outside working hours.", icon: Route },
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
    related: ["team-inbox", "whatsapp-business-api", "click-to-whatsapp-ads"],
  },
  {
    slug: "click-to-whatsapp-ads",
    name: "Click-to-WhatsApp Ads",
    icon: MousePointerClick,
    blurb: "Send Facebook and Instagram ad clicks straight into a qualifying WhatsApp conversation.",
    metaTitle: "Click-to-WhatsApp ads that convert",
    metaDescription:
      "Run Click-to-WhatsApp ads on Facebook and Instagram and greet every click with a qualifying chatbot. Track cost per lead and revenue per ad in OmniConnect.",
    title: "Every ad click becomes a conversation, not a bounce.",
    subtitle:
      "Click-to-WhatsApp ads open a chat instead of a landing page. OmniConnect greets each click with the right flow, qualifies the lead and reports cost per conversation.",
    visual: "ctwa",
    stats: [
      { value: 2.6, suffix: "x", label: "more leads than landing pages" },
      { value: 72, suffix: " hrs", label: "free messaging window after a click" },
      { value: 31, suffix: "%", label: "lower cost per lead" },
    ],
    highlights: [
      { title: "Ad-specific welcome flows", body: "Greet each ad with its own flow so the conversation continues the ad's promise.", icon: Target },
      { title: "Lead qualification", body: "Ask budget, location or intent with buttons, then route hot leads to sales.", icon: Filter },
      { title: "Cost per conversation", body: "Import ad spend and see cost per lead, per qualified lead and per sale.", icon: BarChart3 },
      { title: "Retarget in chat", body: "Follow up for 72 hours at no template cost while the entry window is open.", icon: Repeat },
    ],
    steps: [
      { title: "Connect your ad account", body: "Link Meta Ads so OmniConnect can read campaigns and spend." },
      { title: "Map ads to flows", body: "Choose the welcome flow each ad or ad set should start." },
      { title: "Launch and measure", body: "Watch leads, conversions and cost per sale by ad." },
    ],
    benefits: [
      "Ad, ad set and campaign recorded on every contact",
      "Automatic tagging of ad leads for later broadcasts",
      "Audience sync back to Meta for lookalikes",
      "Works with Facebook, Instagram and Messenger placements",
    ],
    faqs: [
      { q: "What is the 72-hour free window?", a: "When someone messages you from a Click-to-WhatsApp ad, Meta waives conversation charges for 72 hours, so follow-ups in that window cost nothing extra." },
      { q: "Can I create ads from OmniConnect?", a: "You can create and boost Click-to-WhatsApp ads from OmniConnect, or keep using Ads Manager and just connect the account for tracking." },
      { q: "How is a lead attributed to an ad?", a: "Meta passes the ad identifier with the first message. OmniConnect stores it on the contact and carries it through to any order." },
    ],
    related: ["no-code-chatbots", "campaigns", "instagram-automation"],
  },
  {
    slug: "instagram-automation",
    name: "Instagram Automation",
    icon: Camera,
    blurb: "Auto-reply to comments and DMs, run giveaways and move warm leads to WhatsApp.",
    metaTitle: "Instagram DM and comment automation",
    metaDescription:
      "Automatically reply to Instagram comments and DMs, capture leads from Reels and Stories, and manage Instagram conversations in the same inbox as WhatsApp.",
    title: "Turn comments, story replies and DMs into customers.",
    subtitle:
      "When someone comments a keyword on your Reel, OmniConnect replies publicly, sends the link by DM and captures their details, all in the same inbox as WhatsApp.",
    visual: "instagram",
    stats: [
      { value: 5, suffix: "x", label: "more DMs from comment triggers" },
      { value: 90, suffix: " sec", label: "to set up a keyword reply" },
      { value: 1, label: "inbox for Instagram and WhatsApp" },
    ],
    highlights: [
      { title: "Comment-to-DM", body: "Reply to a keyword comment publicly and send the details privately.", icon: AtSign },
      { title: "Story and mention replies", body: "Thank people for mentions and answer story replies automatically.", icon: Sparkles },
      { title: "Lead capture", body: "Collect email or phone in the DM and save it to the contact profile.", icon: UserCheck },
      { title: "Shared inbox", body: "Instagram DMs are assigned and answered alongside WhatsApp chats.", icon: Inbox },
    ],
    steps: [
      { title: "Connect Instagram", body: "Link an Instagram professional account through Meta login." },
      { title: "Pick a trigger", body: "Choose a post, Reel or story and the keywords to listen for." },
      { title: "Write the replies", body: "Set the public reply and the DM sequence that follows." },
    ],
    benefits: [
      "Per-post or account-wide keyword triggers",
      "Follower-only gating for giveaways",
      "Move warm leads to WhatsApp with one button",
      "Engagement and conversion reporting per post",
    ],
    faqs: [
      { q: "Is Instagram automation allowed by Meta?", a: "Yes. OmniConnect uses the official Instagram Messaging API and follows its 24-hour messaging rules." },
      { q: "Do I need a business account?", a: "You need an Instagram professional account (business or creator) linked to a Facebook Page." },
      { q: "Can the same flow run on WhatsApp?", a: "Yes. Most no-code flow blocks work on both channels." },
    ],
    related: ["click-to-whatsapp-ads", "team-inbox", "no-code-chatbots"],
  },
  {
    slug: "automation",
    name: "Automation & Workflows",
    icon: Zap,
    blurb: "Trigger messages from store events, CRM changes, forms and schedules.",
    metaTitle: "WhatsApp automation and workflows",
    metaDescription:
      "Automate WhatsApp messages for abandoned carts, order updates, payment reminders and follow-ups. Trigger workflows from Shopify, HubSpot, forms and webhooks.",
    title: "The follow-ups you meant to send, sent on time, every time.",
    subtitle:
      "Workflows listen for events in your store, CRM or forms and send the right WhatsApp message, update a field or assign a chat, without anyone remembering to do it.",
    visual: "automation",
    stats: [
      { value: 18, suffix: "%", label: "of abandoned carts recovered" },
      { value: 12, suffix: " hrs", label: "saved per agent each week" },
      { value: 50, suffix: "+", label: "ready-made recipes" },
    ],
    highlights: [
      { title: "Event triggers", body: "Order placed, cart abandoned, deal stage changed, form submitted or webhook received.", icon: Zap },
      { title: "Delays and conditions", body: "Wait an hour, check if they've paid, then decide what to send.", icon: GitBranch },
      { title: "Actions beyond messages", body: "Tag, assign, update CRM fields or call your own endpoint.", icon: Webhook },
      { title: "Recipe library", body: "Start from tested workflows for COD confirmation, reviews and renewals.", icon: BookOpenCheck },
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
      { q: "Which apps can trigger workflows?", a: "Shopify, WooCommerce, HubSpot, Zoho, Google Sheets, Razorpay, form tools and anything that can send a webhook." },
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
      "Sell on WhatsApp with catalogues, carts and in-chat payments via Razorpay and UPI. Send order updates and recover COD orders automatically.",
    title: "Browse, cart and pay without leaving WhatsApp.",
    subtitle:
      "Sync your catalogue, let customers build a cart in chat and collect payment through Razorpay or UPI. Order confirmations and shipping updates follow automatically.",
    visual: "commerce",
    stats: [
      { value: 23, suffix: "%", label: "higher conversion than web checkout" },
      { value: 2, suffix: " taps", label: "from product to payment" },
      { value: 40, suffix: "%", label: "of COD orders moved to prepaid" },
    ],
    highlights: [
      { title: "Catalogue sync", body: "Products, prices and stock stay in sync with Shopify or WooCommerce.", icon: ShoppingBag },
      { title: "In-chat payments", body: "Send payment links or native WhatsApp payment requests via Razorpay and UPI.", icon: CreditCard },
      { title: "Order updates", body: "Confirmation, dispatch and delivery messages triggered by your store.", icon: Receipt },
      { title: "COD confirmation", body: "Confirm cash-on-delivery orders and offer a prepaid discount.", icon: RefreshCcw },
    ],
    steps: [
      { title: "Connect your store", body: "Link Shopify or WooCommerce to import products." },
      { title: "Connect payments", body: "Add your Razorpay account for links and UPI requests." },
      { title: "Switch on recipes", body: "Enable order updates, cart recovery and COD confirmation." },
    ],
    benefits: [
      "Multi-product messages and single-product cards",
      "Payment status written back to the order",
      "Reorder reminders based on purchase history",
    ],
    faqs: [
      { q: "Which payment providers are supported?", a: "Razorpay is built in, including UPI. Other gateways can be connected through payment links or webhooks." },
      { q: "Do I need a Shopify store?", a: "No. You can manage a catalogue directly in Meta Commerce Manager and sync it to OmniConnect." },
    ],
    related: ["automation", "campaigns", "whatsapp-chatbot"],
  },
  {
    slug: "analytics",
    name: "Analytics & Reports",
    icon: BarChart3,
    blurb: "Campaign revenue, agent performance and bot containment in one dashboard.",
    metaTitle: "WhatsApp analytics and reporting",
    metaDescription:
      "Measure WhatsApp campaign revenue, agent response times, bot resolution and conversation costs in OmniConnect's reporting dashboards.",
    title: "Know what every conversation is worth.",
    subtitle:
      "Dashboards for marketing, sales and support teams show revenue by campaign, response time by agent and how many chats your bots resolve, with exports when you need them.",
    visual: "analytics",
    stats: [
      { value: 25, suffix: "+", label: "ready-made reports" },
      { value: 15, suffix: " min", label: "data freshness" },
      { value: 1, label: "click to export to Sheets" },
    ],
    highlights: [
      { title: "Campaign revenue", body: "Delivered, read, clicked and orders, per campaign and per template.", icon: BarChart3 },
      { title: "Team performance", body: "First response time, resolution time and CSAT by agent and team.", icon: Users },
      { title: "Bot containment", body: "How many conversations bots resolve and where users drop off.", icon: Bot },
      { title: "Cost tracking", body: "Meta conversation charges by category, so finance sees no surprises.", icon: Globe },
    ],
    steps: [
      { title: "Connect sources", body: "Link your store and ad accounts for revenue and spend." },
      { title: "Pick dashboards", body: "Start with marketing, sales or support presets." },
      { title: "Share and schedule", body: "Email weekly snapshots or export to Google Sheets." },
    ],
    benefits: ["Scheduled email reports", "CSV and Google Sheets export", "Role-based dashboard access"],
    faqs: [
      { q: "Can I build custom reports?", a: "Yes. Filter any report by team, label, channel, campaign or date range and save it as a view." },
    ],
    related: ["campaigns", "team-inbox", "click-to-whatsapp-ads"],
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
  "click-to-whatsapp-ads",
  "instagram-automation",
];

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
  MessagesSquare,
  Sparkles,
  MessageSquareShare,
  Target,
  Mail,
  Kanban,
  CalendarDays,
  CalendarCheck,
  KeyRound,
  Layers,
  Lock,
  Eye,
  Fingerprint,
  UserCog,
  Voicemail,
  PhoneForwarded,
  Mic,
  AudioLines,
  Truck,
  TicketPercent,
  MapPin,
  Heart,
  Reply,
  Coins,
  ListChecks,
  MailX,
  LayoutTemplate,
  Smartphone,
  Network,
  DatabaseBackup,
  MousePointerClick,
  FileText,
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
  | "analytics"
  | "omnichannel"
  | "copilot"
  | "comment-dm"
  | "ads"
  | "voice"
  | "crm"
  | "email"
  | "bookings"
  | "security";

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
  /** Accounts the customer brings themselves (Twilio, Meta ad account, Shopify…). Shown plainly on the page. */
  requires?: string;
  faqs: { q: string; a: string }[];
  related: string[];
};

export const features: FeatureDetail[] = [
  {
    slug: "omnichannel-inbox",
    name: "Omnichannel Inbox",
    icon: MessagesSquare,
    blurb: "WhatsApp, Instagram, Messenger, Telegram, SMS, email and website chat in one inbox.",
    metaTitle: "Omnichannel inbox for WhatsApp, Instagram, Messenger, SMS and email",
    metaDescription:
      "Answer WhatsApp, Instagram DMs, Facebook Messenger, Telegram, SMS, email and website chat from one shared inbox. Channel tabs, channel access per teammate and one customer record.",
    title: "Every channel your customers use, answered from one inbox.",
    subtitle:
      "WhatsApp comes first, and Instagram DMs, Facebook Messenger, Telegram, SMS, email and your website chat sit right beside it. Same tools, same customer record, one place to work.",
    visual: "omnichannel",
    stats: [
      { value: "Seven channels", label: "WhatsApp, Instagram, Messenger, Telegram, SMS, email, website chat" },
      { value: "Channel tabs", label: "see one channel at a time, or all of them" },
      { value: "One record", label: "per customer, whichever channel they use" },
    ],
    highlights: [
      { title: "Instagram and Messenger", body: "Connect your Facebook Page and Instagram account. DMs land in the inbox and you reply from there.", icon: MessageCircle },
      { title: "Telegram", body: "Connect a Telegram bot and answer its chats alongside WhatsApp.", icon: Send },
      { title: "SMS with Twilio or Exotel", body: "Send and receive text messages on your own Twilio or Exotel number, including DLT details for India.", icon: Smartphone },
      { title: "Email over IMAP and SMTP", body: "Connect any mailbox. New mail becomes a conversation, and replies go out from your own address.", icon: Mail },
      { title: "Website chat", body: "Add a chat button to your site with your colours and greeting. Visitors chat with the same team.", icon: Globe },
      { title: "Channel access per teammate", body: "Decide who works which channel. A teammate only sees and is assigned chats on their channels.", icon: UserCog },
    ],
    steps: [
      { title: "Connect your channels", body: "Link WhatsApp first, then add Instagram, Messenger, Telegram, SMS, email or website chat from settings." },
      { title: "Choose who works where", body: "Give each teammate access to the channels they handle." },
      { title: "Reply from one place", body: "Use channel tabs to focus, or work every channel in a single list." },
    ],
    benefits: [
      "Start a new chat on SMS, email or WhatsApp from the inbox",
      "Quick replies saved per channel, with attachments",
      "Chatbots, the AI agent and rules work on connected channels too",
      "Campaigns can send on any connected channel",
      "Edit a contact's details without leaving the chat",
    ],
    requires:
      "SMS needs your own Twilio or Exotel account. Instagram and Messenger need a Facebook Page you manage. Email needs the IMAP and SMTP details of your mailbox.",
    faqs: [
      { q: "Can I message anyone on Instagram or Messenger?", a: "You can reply to people who have written to your Page or Instagram account. Meta lets businesses reply freely within 24 hours of the customer's last message." },
      { q: "Which email providers work?", a: "Any mailbox that offers IMAP and SMTP, which covers most business email. OmniConnect checks the mailbox every few minutes and sends from your own address." },
      { q: "Do I need WhatsApp to use the other channels?", a: "WhatsApp is the heart of OmniConnect, but each channel connects on its own. You can add the others whenever you are ready." },
    ],
    related: ["team-inbox", "whatsapp-chatbot", "campaigns"],
  },
  {
    slug: "team-inbox",
    name: "Team Inbox",
    icon: Inbox,
    blurb: "Assignment, notes, tags, quick replies and AI suggestions for every chat your team handles.",
    metaTitle: "Shared team inbox for sales and support",
    metaDescription:
      "Give your whole team one shared inbox. Auto-assign chats, leave private notes, use quick replies and AI reply suggestions, and control which channels each teammate sees.",
    title: "One shared inbox. Your whole team behind it.",
    subtitle:
      "Every conversation is routed to the right person, answered with full context, and never lost when someone logs off. It works the same on WhatsApp and every other channel you connect.",
    visual: "inbox",
    stats: [
      { value: "One number", label: "shared by your whole team" },
      { value: "Clear owners", label: "every chat assigned to an agent or team" },
      { value: "Full context", label: "notes, tags and history beside every chat" },
    ],
    highlights: [
      { title: "Smart assignment", body: "Round-robin, load-based or rule-based routing, so new chats reach someone who can answer.", icon: UserCheck },
      { title: "Private notes and mentions", body: "Discuss a customer with a teammate inside the thread. The customer never sees it.", icon: StickyNote },
      { title: "Tags and filters", body: "Tag chats as hot lead, refund or VIP and filter by tag, status, channel or assignee.", icon: Tags },
      { title: "Quick replies with attachments", body: "Save answers per channel, with images or files attached, and send them in two clicks.", icon: Reply },
      { title: "AI reply suggestions", body: "Get a suggested reply and a short summary of long chats, then edit before you send.", icon: Sparkles },
      { title: "Business hours and away replies", body: "Set working hours and send an automatic away message when the team is offline.", icon: Timer },
    ],
    steps: [
      { title: "Connect your number", body: "Link your WhatsApp Business API number in a guided setup, then add other channels if you like." },
      { title: "Invite your team", body: "Add teammates, give them roles and channels, and choose how chats are shared out." },
      { title: "Set your hours", body: "Define working hours, the away message and your quick replies." },
    ],
    benefits: [
      "Channel access per teammate",
      "Phone-number masking for agents who don't need to see numbers",
      "WhatsApp groups managed from the same app",
      "Notifications in the browser and on mobile",
      "Agent and team reports on first response and resolution time",
    ],
    faqs: [
      { q: "Can several agents use one WhatsApp number at the same time?", a: "Yes. The WhatsApp Business API supports many people on one number, and OmniConnect gives each conversation an owner so replies never overlap." },
      { q: "Can a teammate see only some channels?", a: "Yes. Administrators choose which channels each teammate works. Chats on other channels stay hidden from them and are never assigned to them." },
      { q: "Do WhatsApp calls appear in the same inbox?", a: "Yes. WhatsApp Business calls ring in the browser and are logged on the same conversation as the chat." },
    ],
    related: ["omnichannel-inbox", "whatsapp-business-calling", "ai-copilot"],
  },
  {
    slug: "campaigns",
    name: "Campaigns",
    icon: Send,
    blurb: "Send personalised campaigns on WhatsApp or any channel, with fallbacks and clear reports.",
    metaTitle: "WhatsApp and multi-channel campaigns",
    metaDescription:
      "Send personalised WhatsApp broadcasts, or run campaigns on SMS, Telegram, Messenger, Instagram and email with fallback channels. Schedule sends, run drips and track delivery and reads.",
    title: "Campaigns people actually open, read and reply to.",
    subtitle:
      "Send approved WhatsApp templates to the right segment at the right time. If a message can't reach someone on WhatsApp, the next channel you picked tries for you.",
    visual: "campaign",
    stats: [
      { value: "Any channel", label: "WhatsApp, SMS, Telegram, Messenger, Instagram or email" },
      { value: "Fallbacks", label: "the next channel tries when one can't deliver" },
      { value: "Clear reporting", label: "sent, delivered, read and failed per channel" },
    ],
    highlights: [
      { title: "Segments that update themselves", body: "Build audiences from tags and contact details. They are counted again before every send.", icon: Filter },
      { title: "Fallback channels", body: "Try WhatsApp first, then SMS or another channel for people WhatsApp couldn't reach. Each person gets the message once.", icon: Layers },
      { title: "Rich templates", body: "Images, video, documents and buttons, with a live preview and a test send to your own phone.", icon: Megaphone },
      { title: "Scheduling", body: "Send now or queue a campaign for later, and unschedule it if plans change.", icon: CalendarClock },
      { title: "Drips and sequences", body: "Enrol contacts in a timed series of messages instead of a single blast.", icon: RefreshCcw },
      { title: "Quality guardrails", body: "Opted-out, blocked and invalid contacts are skipped on every channel to protect your number.", icon: ShieldCheck },
    ],
    steps: [
      { title: "Pick an audience", body: "Choose opted-in contacts, a list, tags or a saved segment." },
      { title: "Compose and choose channels", body: "Select a template or write a message, then add fallback channels if you want them." },
      { title: "Send or schedule", body: "Launch now or schedule it, then watch results per channel." },
    ],
    benefits: [
      "Template submission and approval tracking inside OmniConnect",
      "Personalisation with any contact field",
      "Automatic retries for messages that fail to send",
      "Results split by channel, including what the fallback delivered",
      "Replies flow straight into the team inbox",
    ],
    requires: "SMS campaigns run on your own Twilio or Exotel account. Email campaigns send from a mailbox you connect.",
    faqs: [
      { q: "Do I need customers' permission to message them?", a: "Yes. WhatsApp requires opt-in for business-initiated messages. OmniConnect stores the opt-in source and stops sending to anyone who opts out." },
      { q: "Who can a fallback channel reach?", a: "SMS reaches any contact with a phone number. Telegram, Messenger and Instagram reach people who have written to you there, and Messenger and Instagram only within 24 hours of their last message." },
      { q: "Are Meta's messaging charges included?", a: "No. Meta bills its per-message charges to your own WhatsApp Business Account, and OmniConnect adds no markup." },
    ],
    related: ["email-marketing", "automation", "analytics"],
  },
  {
    slug: "email-marketing",
    name: "Email Marketing",
    icon: Mail,
    blurb: "Connect your mailbox, design email templates and send campaigns with one-click unsubscribe.",
    metaTitle: "Email campaigns and a shared email inbox",
    metaDescription:
      "Connect any mailbox over IMAP and SMTP, answer email in the team inbox, build email templates with blocks and send email campaigns with a one-click unsubscribe link.",
    title: "Email that lives next to your chats, not in another tool.",
    subtitle:
      "Connect the mailbox you already use. Customer emails arrive in the team inbox, and you can send designed email campaigns to the same contacts you message on WhatsApp.",
    visual: "email",
    stats: [
      { value: "Your mailbox", label: "connected over IMAP and SMTP" },
      { value: "Block editor", label: "for titles, text, images and buttons" },
      { value: "One-click unsubscribe", label: "in every campaign email" },
    ],
    highlights: [
      { title: "Email in the team inbox", body: "New mail becomes a conversation. Reply in the same thread, or start a new one with its own subject.", icon: Inbox },
      { title: "Email templates", body: "Build emails from blocks: title, text, image, button, divider and footer. Preview before you save.", icon: LayoutTemplate },
      { title: "Merge tags", body: "Add the contact's name, email, phone or your business name to the subject and body.", icon: FileText },
      { title: "Unsubscribe that respects channels", body: "Campaign emails carry an unsubscribe link and header. People who unsubscribe stop getting campaign email.", icon: MailX },
    ],
    steps: [
      { title: "Connect a mailbox", body: "Enter your IMAP and SMTP details. OmniConnect tests both before saving." },
      { title: "Design a template", body: "Build an email from blocks and send yourself a test." },
      { title: "Send a campaign", body: "Pick an audience and send on email, or add email as a fallback channel." },
    ],
    benefits: [
      "Passwords stored encrypted",
      "Test sends to any address",
      "Send a saved template inside an email conversation",
      "Email as a fallback channel for WhatsApp campaigns",
    ],
    requires: "You need a mailbox that supports IMAP and SMTP, such as most business email providers.",
    faqs: [
      { q: "Does unsubscribing from email stop WhatsApp messages too?", a: "No. An email unsubscribe stops campaign email only. WhatsApp opt-outs are handled separately." },
      { q: "Which mail services can I connect?", a: "Any service that offers IMAP and SMTP access. Many providers ask you to create an app password for this." },
    ],
    related: ["campaigns", "omnichannel-inbox", "automation"],
  },
  {
    slug: "whatsapp-chatbot",
    name: "AI Agent",
    icon: Bot,
    blurb: "An AI agent trained on your documents, website and catalogue that answers like your best rep.",
    metaTitle: "AI agent for WhatsApp, chat and phone",
    metaDescription:
      "Launch an AI agent that learns from your PDFs, web pages and Google Sheets, answers on WhatsApp and your other channels, and hands off to a human with the full conversation.",
    title: "An AI agent that knows your business and knows when to hand off.",
    subtitle:
      "Train it on your documents, web pages and product details. It answers questions, recommends products and captures leads, then passes complex chats to your team.",
    visual: "ai-agent",
    stats: [
      { value: "Your knowledge", label: "PDFs, Word files, web pages and Google Sheets" },
      { value: "Every channel", label: "WhatsApp, Instagram, Messenger, Telegram and website chat" },
      { value: "Human handoff", label: "when a person is the better answer" },
    ],
    highlights: [
      { title: "Learns from your content", body: "Upload PDFs, Word and text files, add web pages or a Google Sheet, or save answers from past chats.", icon: BookOpenCheck },
      { title: "Speaks your customers' language", body: "Replies in the language the customer writes in, including Hinglish.", icon: Languages },
      { title: "Your choice of model", body: "Use our built-in AI or your own key from OpenAI, Anthropic Claude, Google Gemini and others.", icon: Zap },
      { title: "Graceful handoff", body: "Hands the chat to a person when asked or when it isn't sure, with the conversation so far.", icon: UserCheck },
    ],
    steps: [
      { title: "Add your knowledge", body: "Upload documents, add web pages and connect a sheet." },
      { title: "Set the guardrails", body: "Write its instructions, tone and the topics to hand to a person." },
      { title: "Test and go live", body: "Chat with the agent in preview, then switch it on." },
    ],
    benefits: [
      "Works alongside no-code flows for structured journeys",
      "Can answer phone calls as a voice bot",
      "Answer logs so you can see what it said",
      "Several agents for different brands or teams",
    ],
    faqs: [
      { q: "Will the AI make things up?", a: "Answers are grounded in the sources you provide, and you control its instructions. When it can't answer, it hands the chat to your team instead of guessing." },
      { q: "Can I combine AI with fixed flows?", a: "Yes. Use flows for structured steps like collecting an address, and let the AI handle open questions in between." },
      { q: "Can I use my own OpenAI or Claude key?", a: "Yes. Add your own key in settings, choose the model and set monthly spending limits. Replies on your own key don't count toward the plan's AI allowance." },
    ],
    related: ["ai-copilot", "no-code-chatbots", "phone-voice"],
  },
  {
    slug: "ai-copilot",
    name: "AI Copilot",
    icon: Sparkles,
    blurb: "Ask questions about your workspace and let AI propose changes you confirm with one click.",
    metaTitle: "AI Copilot and bring-your-own AI keys",
    metaDescription:
      "Ask OmniConnect's AI Copilot about your chats, contacts and campaigns, let it propose changes you confirm, and run every AI feature on your own OpenAI, Claude or Gemini key with spending limits.",
    title: "Ask your workspace a question. Confirm the change it suggests.",
    subtitle:
      "Copilot answers questions about your chats, contacts and campaigns. When something needs doing, it proposes the change and nothing happens until you confirm it.",
    visual: "copilot",
    stats: [
      { value: "Plain questions", label: "about chats, contacts, deals and campaigns" },
      { value: "You confirm", label: "every change before it runs" },
      { value: "Your own keys", label: "OpenAI, Claude, Gemini and more, with limits" },
    ],
    highlights: [
      { title: "Answers from your data", body: "Ask how many chats are open, which campaign did best or how orders went this month.", icon: MessagesSquare },
      { title: "Changes you approve", body: "Close, assign or tag chats, add contacts and deals, or switch a chatbot on or off. Each one waits for your confirmation.", icon: ListChecks },
      { title: "Respects roles", body: "Copilot can only suggest what your role allows, and keeps a record of who confirmed what.", icon: ShieldCheck },
      { title: "AI across the product", body: "Reply suggestions, chat summaries, campaign copy and flow edits described in plain words.", icon: Sparkles },
      { title: "Bring your own AI keys", body: "Connect OpenAI, Anthropic Claude, Google Gemini, Groq, DeepSeek, xAI, Mistral or OpenRouter.", icon: KeyRound },
      { title: "Spending limits", body: "Set monthly token or cost limits per provider, get a warning before you reach them and see usage by feature.", icon: Coins },
    ],
    steps: [
      { title: "Open Copilot", body: "Ask a question in plain words from anywhere in the app." },
      { title: "Review the suggestion", body: "Copilot explains what it will change and for whom." },
      { title: "Confirm or cancel", body: "Nothing runs until you confirm, and each suggestion runs once." },
    ],
    benefits: [
      "Pick a different model per feature: inbox, AI agent, voice bot, Copilot, flows and copywriting",
      "Keys are checked before saving and never shown again",
      "Usage by day, feature and model",
      "Built-in AI if you don't want to manage keys",
    ],
    faqs: [
      { q: "Can Copilot change things on its own?", a: "No. It proposes a change and shows the details. It only runs when you confirm, and only if your role allows it." },
      { q: "What happens when my own key reaches its limit?", a: "You get a warning at the level you choose. When the limit is reached, AI features on that key pause until next month or until you raise the limit." },
      { q: "Which AI providers can I use?", a: "OpenAI, Anthropic Claude, Google Gemini, Groq, DeepSeek, xAI, Mistral and OpenRouter, or the built-in AI." },
    ],
    related: ["whatsapp-chatbot", "team-inbox", "security-roles"],
  },
  {
    slug: "no-code-chatbots",
    name: "No-code Chatbots",
    icon: Workflow,
    blurb: "Design chat and phone flows on a visual canvas with buttons, forms, conditions and API calls.",
    metaTitle: "No-code chatbot and IVR builder",
    metaDescription:
      "Build chatbots and phone menus on a drag-and-drop canvas. Buttons, lists, WhatsApp Flows forms, conditions, payments, Google Sheets and API calls, with no code.",
    title: "Draw the conversation. OmniConnect runs it.",
    subtitle:
      "Lay out lead capture, order tracking, booking or a phone menu as blocks on a canvas. Connect them with conditions and API calls, test them, and publish without a developer.",
    visual: "flow",
    stats: [
      { value: "Visual canvas", label: "drag, drop and connect blocks" },
      { value: "Chat and voice", label: "chatbots and phone menus in one builder" },
      { value: "No code", label: "needed to build or publish" },
    ],
    highlights: [
      { title: "Visual canvas", body: "Blocks for messages, questions, buttons, lists and media. See the whole journey at once.", icon: Workflow },
      { title: "Conditions and branching", body: "Route by answer, tag, time of day or any contact detail.", icon: GitBranch },
      { title: "WhatsApp Flows forms", body: "Collect details in native in-chat forms instead of one question at a time.", icon: BookOpenCheck },
      { title: "Payments, sheets and webhooks", body: "Ask for payment, add a row to Google Sheets or call your own system mid-conversation.", icon: Webhook },
      { title: "Voice flows", body: "Build phone menus: say a message, press 1 for sales, take a voicemail, transfer the call.", icon: Mic },
      { title: "Edit with AI", body: "Describe a change in plain words and let AI update the flow for you to review.", icon: Sparkles },
    ],
    steps: [
      { title: "Start from a template", body: "Pick lead capture, FAQ, booking or order tracking, or start blank." },
      { title: "Shape the flow", body: "Edit copy, add branches and connect the tools you already use." },
      { title: "Test and publish", body: "Try it in the simulator, then go live on a keyword, link, ad or phone line." },
    ],
    benefits: [
      "Drafts stay private until you publish",
      "A simulator to walk through the flow before customers see it",
      "Run counts for every chatbot",
      "Hand off to a person or the AI agent at any step",
    ],
    faqs: [
      { q: "Do I need a developer to build flows?", a: "No. Everything is drag and drop. Developers can add webhook blocks for custom lookups if you need them." },
      { q: "Can a flow send data to my other tools?", a: "Yes. Webhook blocks call your own systems, and Google Sheets blocks add answers to a spreadsheet." },
      { q: "Can the same builder answer phone calls?", a: "Yes. A voice flow answers calls on a Twilio number you connect, with menus, key presses, spoken answers, voicemail and transfers." },
    ],
    related: ["whatsapp-chatbot", "phone-voice", "automation"],
  },
  {
    slug: "automation",
    name: "Automation & Workflows",
    icon: Zap,
    blurb: "Rules, keyword replies, drips, sequences and order updates that run on their own.",
    metaTitle: "WhatsApp automation and workflows",
    metaDescription:
      "Automate follow-ups, order updates, payment reminders and lead routing. Rules, keyword replies, drips, sequences and order automations for Shopify and WooCommerce.",
    title: "The follow-ups you meant to send, sent on time, every time.",
    subtitle:
      "Rules listen for what happens in your chats and payments and send the right message, tag a contact or assign a chat, without anyone remembering to do it.",
    visual: "automation",
    stats: [
      { value: "Triggers", label: "from chats, contact fields and payments" },
      { value: "Drips and sequences", label: "follow-ups that go out on time" },
      { value: "Rules", label: "that tag, assign and reply for you" },
    ],
    highlights: [
      { title: "Triggers", body: "A new message or keyword, a contact field added or changed, a payment received, or a customer who has gone quiet.", icon: Zap },
      { title: "Sequences and drips", body: "Enrol a contact and send the next message after the wait you set.", icon: GitBranch },
      { title: "Actions beyond messages", body: "Route the chat, update a contact field, start a chatbot or the AI agent, send a payment request or add a row to Google Sheets.", icon: Webhook },
      { title: "Follow up when customers go quiet", body: "Send a nudge if a customer hasn't replied, and cancel it the moment they do.", icon: Timer },
    ],
    steps: [
      { title: "Choose a trigger", body: "Pick what starts the rule: a message, a field change or a payment." },
      { title: "Add actions", body: "Reply, route, tag, start a flow or start a sequence." },
      { title: "Turn it on", body: "Switch rules on and off, and see how often each one ran." },
    ],
    benefits: [
      "Abandoned cart and cash-on-delivery recipes",
      "Order automations for Shopify and WooCommerce",
      "Run counts for every rule",
      "Business hours so customers aren't messaged at night",
    ],
    faqs: [
      { q: "Which apps can trigger automations?", a: "Shopify and WooCommerce order events, Razorpay and Creem payments, and HubSpot workflows, which can send WhatsApp messages. Your own systems can use the REST API." },
      { q: "Do automations use template messages?", a: "Messages outside WhatsApp's 24-hour service window must use approved templates. OmniConnect tells you which is needed." },
    ],
    related: ["campaigns", "commerce-payments", "no-code-chatbots"],
  },
  {
    slug: "comment-to-dm",
    name: "Comment to DM",
    icon: MessageSquareShare,
    blurb: "Reply to Instagram and Facebook comments automatically and send a private message.",
    metaTitle: "Instagram and Facebook comment to DM automation",
    metaDescription:
      "Turn Instagram and Facebook comments into conversations. Like the comment, reply publicly and send a private DM automatically, then continue with a chatbot or the AI agent.",
    title: "Every comment on your post becomes a conversation.",
    subtitle:
      "When someone comments \"price\" or \"link\" on your Instagram or Facebook post, OmniConnect replies under the comment and sends them a private message in seconds.",
    visual: "comment-dm",
    stats: [
      { value: "Instagram and Facebook", label: "posts on the accounts you connect" },
      { value: "Public reply and DM", label: "sent automatically" },
      { value: "Follow-up", label: "with a chatbot or the AI agent" },
    ],
    highlights: [
      { title: "Keyword or AI matching", body: "Trigger on keywords you choose, or let AI decide if a comment is asking about your offer.", icon: Sparkles },
      { title: "Like, reply and DM", body: "Like the comment, post a public reply and send a private message, in any combination.", icon: Heart },
      { title: "Pick the posts", body: "Run a rule on every post or only on the posts you choose.", icon: ListChecks },
      { title: "Continue the chat", body: "When they answer the DM, start a chatbot flow or hand it to the AI agent.", icon: Bot },
    ],
    steps: [
      { title: "Connect your accounts", body: "Sign in with Facebook and pick your Page and Instagram account." },
      { title: "Create a rule", body: "Choose posts, keywords, the public reply and the private message." },
      { title: "Switch it on", body: "Watch comments, replies and DMs sent in the activity log." },
    ],
    benefits: [
      "Your own comments and replies are ignored",
      "Each comment is answered once",
      "Activity log with every comment and what was sent",
      "Replies land in the team inbox",
    ],
    requires: "You need a Facebook Page you manage, and an Instagram professional account linked to it for Instagram.",
    faqs: [
      { q: "Does it work on Reels and live videos?", a: "It works on comments on your Instagram posts and Reels, Instagram live comments, and posts on your Facebook Page." },
      { q: "Will the private message break Meta's rules?", a: "Meta allows one private reply to a comment. OmniConnect sends one, and the conversation continues only if the person answers." },
    ],
    related: ["ads-lead-generation", "omnichannel-inbox", "whatsapp-chatbot"],
  },
  {
    slug: "ads-lead-generation",
    name: "Ads & Lead Generation",
    icon: Target,
    blurb: "Build Meta ads that start chats or collect leads, with targeting, placements and lead sync.",
    metaTitle: "Click-to-WhatsApp ads and Meta lead ads",
    metaDescription:
      "Create Meta ads from OmniConnect: click to WhatsApp, Messenger or Instagram, traffic, leads with Instant Forms, sales and awareness. Target by interests, cities and saved audiences, and sync leads automatically.",
    title: "Ads that start conversations, and leads that land where you work.",
    subtitle:
      "Build Facebook and Instagram ads without leaving OmniConnect. Send people straight into a WhatsApp, Messenger or Instagram chat, or collect leads with an Instant Form that syncs on its own.",
    visual: "ads",
    stats: [
      { value: "Seven goals", label: "chats, traffic, leads, sales and awareness" },
      { value: "Real targeting", label: "interests, cities, regions and saved audiences" },
      { value: "Lead sync", label: "new form leads arrive as contacts" },
    ],
    highlights: [
      { title: "Click to chat", body: "Ads that open a WhatsApp, Messenger or Instagram conversation with your business.", icon: MousePointerClick },
      { title: "Lead ads with Instant Forms", body: "Collect leads on Facebook and Instagram. New leads are added to contacts and your team is notified.", icon: ListChecks },
      { title: "Targeting", body: "Choose countries, cities with a radius, regions, interests, and your saved, custom or lookalike audiences.", icon: MapPin },
      { title: "Placements", body: "Let Meta place ads automatically, or choose feeds, Stories, Reels and WhatsApp Status yourself.", icon: Layers },
      { title: "Delivery estimate", body: "See Meta's estimated reach for your audience and budget before you publish.", icon: Gauge },
      { title: "Scheduled social posts", body: "Write and schedule posts to your Facebook Page and Instagram account from the same place.", icon: CalendarClock },
    ],
    steps: [
      { title: "Connect your ad account", body: "Sign in with Facebook and choose your ad account and Page." },
      { title: "Build the campaign", body: "Pick a goal, audience, budget, placements and your ad creative." },
      { title: "Review and switch on", body: "Campaigns are created paused, so you decide when they start spending." },
    ],
    benefits: [
      "Ad leads listed with their source ad, post or form",
      "Lead form checked against the Page before anything is created",
      "Drafts you can come back to",
      "Chats from ads land in the team inbox",
    ],
    requires: "You need your own Meta ad account and a Facebook Page. Meta bills ad spend to your ad account directly.",
    faqs: [
      { q: "Does OmniConnect charge for ad spend?", a: "No. Ad spend is billed by Meta to your own ad account. OmniConnect helps you build the campaign and handle the conversations and leads it brings." },
      { q: "Will my campaign start spending straight away?", a: "No. Campaigns are created paused. You switch them on when you are ready." },
      { q: "What happens to Instant Form leads?", a: "New leads are added to your contacts with the form they came from, and your team gets a notification so they can follow up." },
    ],
    related: ["comment-to-dm", "crm-pipeline", "campaigns"],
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
      "Customers tap call on your WhatsApp profile or a message button. The call rings in the OmniConnect inbox, reaches an available agent and is logged against the conversation.",
    visual: "calling",
    stats: [
      { value: "Free to call", label: "customers call you over WhatsApp" },
      { value: "One timeline", label: "for calls and chats" },
      { value: "In the browser", label: "no desk phone needed" },
    ],
    highlights: [
      { title: "Inbound routing", body: "Incoming calls ring available agents. Each agent can switch off availability when away.", icon: PhoneIncoming },
      { title: "Call buttons in messages", body: "Add a voice-call button to templates so customers can reach you in one tap.", icon: MessageCircle },
      { title: "Call analytics", body: "See call volume, answered and missed calls alongside your inbox reports.", icon: BarChart3 },
      { title: "Calls in the conversation", body: "Each call is logged in the customer's conversation, with an optional written transcript.", icon: Route },
    ],
    steps: [
      { title: "Enable calling", body: "Turn on calling for your number in OmniConnect settings." },
      { title: "Set routing", body: "Pick which teammates take calls and when." },
      { title: "Add call buttons", body: "Place call prompts in templates, flows and your profile." },
    ],
    benefits: [
      "Calls appear in the same timeline as chats",
      "Call volume and answer-rate reporting",
      "Works in the browser, no desk phone needed",
      "Phone lines for regular numbers available too",
    ],
    faqs: [
      { q: "Do customers pay for the call?", a: "No. Calls run over WhatsApp's data connection, so customers call you at no telephone cost." },
      { q: "Can agents make outbound calls?", a: "Yes, once a customer has given call permission in the chat, as WhatsApp requires." },
      { q: "Is calling available in every country?", a: "Availability follows Meta's rollout of WhatsApp Business Calling. Settings show what is enabled for your number." },
    ],
    related: ["phone-voice", "team-inbox", "analytics"],
  },
  {
    slug: "phone-voice",
    name: "Phone & Voice",
    icon: Voicemail,
    blurb: "Phone lines with Twilio or Exotel: IVR menus, AI voice bots, voice campaigns and click-to-call.",
    metaTitle: "Phone lines, IVR and AI voice bots with Twilio and Exotel",
    metaDescription:
      "Connect a Twilio or Exotel number to OmniConnect. Build IVR menus, let an AI voice bot answer calls, run voice campaigns, record calls and ring your team's phones.",
    title: "Your phone number, answered by menus, AI or your team.",
    subtitle:
      "Connect a regular phone number from Twilio or Exotel. Calls can be answered by a phone menu, an AI voice bot or your team, and every call is logged with its recording.",
    visual: "voice",
    stats: [
      { value: "Twilio or Exotel", label: "connect the numbers you already have" },
      { value: "IVR and AI", label: "phone menus and voice bots" },
      { value: "Recordings", label: "and voicemail on every line you choose" },
    ],
    highlights: [
      { title: "Phone menus (IVR)", body: "Press 1 for sales, 2 for support. Build it on the same canvas as your chatbots, with opening hours and transfers.", icon: GitBranch },
      { title: "AI voice bots", body: "A voice bot answers questions from your knowledge base and transfers to a person when needed.", icon: AudioLines },
      { title: "Voice campaigns", body: "Call a segment with a voice bot, within the hours and days you set, with retries and voicemail.", icon: Megaphone },
      { title: "Click-to-call with Exotel", body: "Press call in OmniConnect. Your own phone rings first, then the customer, showing your business number.", icon: PhoneForwarded },
      { title: "Incoming calls ring your team", body: "Exotel calls ring the teammates or numbers you choose, during business hours if you like.", icon: PhoneIncoming },
      { title: "Recordings, voicemail and live calls", body: "Record calls, play voicemails, see calls happening now and track minutes per line.", icon: Voicemail },
    ],
    steps: [
      { title: "Connect a number", body: "Enter your Twilio or Exotel account details and pick the number." },
      { title: "Choose who answers", body: "A voice flow, an AI voice bot, or your team's phones." },
      { title: "Go live", body: "Make a test call, then watch calls, recordings and minutes in one place." },
    ],
    benefits: [
      "Notification when a voicemail is left",
      "Call history with the path each caller took",
      "Written transcripts for AI voice bot calls",
      "Export calls to CSV",
    ],
    requires:
      "Phone lines run on your own Twilio or Exotel account, which bills call charges to you. Voice bots, voice flows and voice campaigns use Twilio numbers. Click-to-call and team ringing use Exotel numbers.",
    faqs: [
      { q: "Do I need a Twilio or Exotel account?", a: "Yes. You connect your own account and number, and the provider bills calls to you. OmniConnect doesn't add a markup." },
      { q: "Can I call customers from my mobile?", a: "With an Exotel number, yes. Press call in OmniConnect and your phone rings first. The customer sees your business number." },
      { q: "Are voice campaigns legal to run?", a: "You confirm you have consent before a voice campaign starts, and calls only go out in the hours and days you set." },
    ],
    related: ["no-code-chatbots", "whatsapp-business-calling", "whatsapp-chatbot"],
  },
  {
    slug: "commerce-payments",
    name: "Commerce & Payments",
    icon: CreditCard,
    blurb: "Catalogue, orders, payment links, Shopify and WooCommerce, abandoned carts and discounts.",
    metaTitle: "WhatsApp commerce, payments, Shopify and WooCommerce",
    metaDescription:
      "Sell on WhatsApp with catalogues, carts and payment links via Razorpay, UPI and Creem. Connect Shopify or WooCommerce for order updates, abandoned carts, fulfilment and discount codes.",
    title: "Browse, cart and pay without leaving the chat.",
    subtitle:
      "Share your catalogue, take orders and collect payment through Razorpay, UPI or Creem. Connect Shopify or WooCommerce and order updates, cart reminders and discounts follow on their own.",
    visual: "commerce",
    stats: [
      { value: "Catalogue and orders", label: "managed next to your chats" },
      { value: "Payment links and UPI QR", label: "via Razorpay or Creem" },
      { value: "Shopify and WooCommerce", label: "orders, carts and updates" },
    ],
    highlights: [
      { title: "WhatsApp catalogue and storefront", body: "Send single- and multi-product messages, and share a storefront link or QR code.", icon: ShoppingBag },
      { title: "In-chat payments", body: "Send a Razorpay or Creem payment link, or a UPI QR code, from the inbox or a chatbot step.", icon: CreditCard },
      { title: "Shopify orders and fulfilment", body: "See Shopify orders, import past ones and mark them fulfilled with tracking, without leaving OmniConnect.", icon: Truck },
      { title: "Abandoned carts", body: "Remind shoppers about the items they left, with a link back to checkout, and see what was recovered.", icon: RefreshCcw },
      { title: "Discount codes", body: "Create codes and send them in a chat. With Shopify connected, they are created in your store too.", icon: TicketPercent },
      { title: "Order automations", body: "Confirmation, dispatch and delivery messages, plus cash-on-delivery confirmation.", icon: Receipt },
    ],
    steps: [
      { title: "Connect your store", body: "Link Shopify or WooCommerce, or manage a catalogue in OmniConnect." },
      { title: "Connect payments", body: "Add your Razorpay or Creem account for payment links." },
      { title: "Switch on recipes", body: "Turn on order updates, cart recovery and COD confirmation." },
    ],
    benefits: [
      "All orders from every source in one list",
      "Payment status written back to the order",
      "Cart recovery report",
      "Storefront QR code for shops and packaging",
    ],
    requires: "Payments go to your own Razorpay or Creem account. Store features need your Shopify or WooCommerce store.",
    faqs: [
      { q: "Which payment providers are supported?", a: "Razorpay, including UPI, and Creem. Both can collect payment from the inbox or as a step in a chatbot flow." },
      { q: "Do I need a Shopify store?", a: "No. You can manage a catalogue in OmniConnect, or connect Shopify or WooCommerce if you sell there." },
    ],
    related: ["automation", "campaigns", "whatsapp-chatbot"],
  },
  {
    slug: "crm-pipeline",
    name: "CRM & Sales Pipeline",
    icon: Kanban,
    blurb: "Contacts, segments and deal pipelines, synced with HubSpot, Salesforce and Zoho CRM.",
    metaTitle: "WhatsApp CRM with pipelines and HubSpot, Salesforce and Zoho sync",
    metaDescription:
      "Track deals on pipeline boards next to your chats, organise contacts with fields and segments, and sync with HubSpot, Salesforce or Zoho CRM using your own field mapping.",
    title: "Deals and contacts that stay next to the conversation.",
    subtitle:
      "Every chat belongs to a contact with fields, tags and history. Move deals across your pipeline, and keep HubSpot, Salesforce or Zoho CRM in step with what was said.",
    visual: "crm",
    stats: [
      { value: "Pipelines", label: "deal boards with your own stages" },
      { value: "Three CRMs", label: "HubSpot, Salesforce and Zoho CRM" },
      { value: "Field mapping", label: "you decide what goes where" },
    ],
    highlights: [
      { title: "Pipeline boards", body: "Create pipelines with your own stages and move deals as they progress.", icon: Kanban },
      { title: "Contacts and fields", body: "Import contacts from a spreadsheet, add your own fields and block numbers you never want to message.", icon: Users },
      { title: "Segments", body: "Group contacts by tags and fields for campaigns, automations and reports.", icon: Filter },
      { title: "CRM sync with field mapping", body: "Connect HubSpot, Salesforce or Zoho CRM and choose which OmniConnect fields fill which CRM fields.", icon: Network },
    ],
    steps: [
      { title: "Bring your contacts", body: "Import a CSV or Excel file, or let chats create contacts for you." },
      { title: "Set up your pipeline", body: "Name your stages and start adding deals." },
      { title: "Connect your CRM", body: "Sign in to HubSpot, Salesforce or Zoho CRM and map your fields." },
    ],
    benefits: [
      "Ad leads and form leads in their own list",
      "Copilot can add contacts and deals for you",
      "Conversations logged to the HubSpot timeline",
      "WhatsApp messages from HubSpot workflows",
    ],
    requires: "CRM sync needs your own HubSpot, Salesforce or Zoho CRM account.",
    faqs: [
      { q: "Which CRMs does OmniConnect sync with?", a: "HubSpot, Salesforce and Zoho CRM. Each has field mapping, so you choose what is sent where." },
      { q: "Do I need an outside CRM at all?", a: "No. Contacts, segments and pipelines are built in. The CRM sync is there if your sales team already lives in one." },
    ],
    related: ["ads-lead-generation", "team-inbox", "bookings-calendar"],
  },
  {
    slug: "bookings-calendar",
    name: "Bookings & Calendar",
    icon: CalendarDays,
    blurb: "Booking links, staff schedules and appointments synced with each person's Google Calendar.",
    metaTitle: "Appointment booking with Google Calendar",
    metaDescription:
      "Share booking links, set working hours per staff member and sync appointments with each person's Google Calendar, so busy times are never double-booked.",
    title: "Let customers book a time without the back-and-forth.",
    subtitle:
      "Share a booking link in a chat, an ad or your website. Customers pick a free slot, and the appointment lands in the right staff member's Google Calendar.",
    visual: "bookings",
    stats: [
      { value: "Booking links", label: "for each service or team" },
      { value: "Per-staff calendars", label: "synced with Google Calendar" },
      { value: "No double booking", label: "busy times block slots" },
    ],
    highlights: [
      { title: "Booking links", body: "Create links with their own duration and staff, and share them anywhere.", icon: CalendarCheck },
      { title: "Staff and working hours", body: "Add staff with their own hours and time zone.", icon: Users },
      { title: "Google Calendar per staff", body: "Each person's appointments go into their own Google Calendar, and their busy times block their slots.", icon: CalendarDays },
      { title: "Appointments in one view", body: "See, move and reassign appointments. Moving one to another person moves the calendar event too.", icon: CalendarClock },
    ],
    steps: [
      { title: "Add your staff", body: "Set each person's working hours and time zone." },
      { title: "Connect Google Calendar", body: "Link your Google account and pick a calendar for each person." },
      { title: "Share a booking link", body: "Send it in chats, campaigns and on your website." },
    ],
    benefits: [
      "Calendar access checked before you save",
      "Works without Google Calendar too",
      "Booking links in chatbot flows and campaigns",
    ],
    requires: "Calendar sync needs a Google account with access to the calendars you choose.",
    faqs: [
      { q: "Do all staff need their own Google Calendar?", a: "No. Staff without one use the workspace calendar. Those with their own get appointments there and their busy times are respected." },
    ],
    related: ["crm-pipeline", "no-code-chatbots", "automation"],
  },
  {
    slug: "analytics",
    name: "Analytics & Reports",
    icon: BarChart3,
    blurb: "Inbox, team, call, campaign and cart-recovery reports, with scheduled emails.",
    metaTitle: "Analytics and reporting for customer conversations",
    metaDescription:
      "Measure response and resolution times by agent and team, WhatsApp calls, campaign delivery per channel and cart recovery, with CSV exports and scheduled email reports.",
    title: "See how every conversation is handled.",
    subtitle:
      "Reports show conversation volumes, first response and resolution time by agent and team, call activity, campaign delivery and recovered carts, with exports when you need them.",
    visual: "analytics",
    stats: [
      { value: "Inbox reports", label: "first response and resolution time by agent and team" },
      { value: "Campaign metrics", label: "per campaign and per channel" },
      { value: "Scheduled reports", label: "emailed to your team" },
    ],
    highlights: [
      { title: "Campaign reports", body: "Sent, delivered, read, failed and clicks, split by channel.", icon: BarChart3 },
      { title: "Team performance", body: "Average first response time and resolution time by agent and team.", icon: Users },
      { title: "Calls and voice", body: "WhatsApp call activity and phone minutes per line.", icon: PhoneCall },
      { title: "Cart recovery", body: "Carts reminded and recovered, so you see what follow-ups earn.", icon: ShoppingBag },
    ],
    steps: [
      { title: "Pick a report", body: "Open inbox, call, campaign or cart recovery analytics." },
      { title: "Filter", body: "Narrow by date range, channel, team or agent." },
      { title: "Share and schedule", body: "Export a CSV or email a scheduled report to your team." },
    ],
    benefits: ["Dashboard with the day's activity", "Scheduled email reports", "Reports only show the channels each person can access"],
    faqs: [
      { q: "Can I build custom reports?", a: "You can filter reports by date range, team, agent and channel, export them as CSV and email them to your team on a schedule." },
    ],
    related: ["campaigns", "team-inbox", "automation"],
  },
  {
    slug: "security-roles",
    name: "Security & Team Roles",
    icon: Lock,
    blurb: "Roles and permissions, 2-step sign-in, number masking, channel access and backups.",
    metaTitle: "Roles, permissions and security",
    metaDescription:
      "Control who sees what with ready-made roles, channel access per teammate and phone-number masking. Protect sign-in with 2-step verification and limit API keys to allowed IPs.",
    title: "The right access for every person on your team.",
    subtitle:
      "Give each teammate a role that fits their job, limit the channels they work, hide numbers they don't need and protect every account with 2-step sign-in.",
    visual: "security",
    stats: [
      { value: "Ready-made roles", label: "from operator to billing manager" },
      { value: "2-step sign-in", label: "with an authenticator app or email code" },
      { value: "Masked numbers", label: "for agents who don't need them" },
    ],
    highlights: [
      { title: "Roles and permissions", body: "Owner, administrator, operator, broadcast, template, contact, automation and billing managers, developer and dashboard viewer.", icon: UserCog },
      { title: "2-step sign-in", body: "Protect accounts with an authenticator app or a code sent by email.", icon: Fingerprint },
      { title: "Phone-number masking", body: "Hide customer numbers from agents who don't need them.", icon: Eye },
      { title: "Channel access", body: "Limit each teammate to the channels they handle.", icon: MessagesSquare },
      { title: "API keys with IP limits", body: "Give developers scoped API keys and limit them to the IP addresses you allow.", icon: KeyRound },
      { title: "Backups", body: "Export a backup of your workspace and import it again when you need to.", icon: DatabaseBackup },
    ],
    steps: [
      { title: "Invite your team", body: "Add teammates by email and pick a role for each." },
      { title: "Limit what they see", body: "Choose channels and switch on number masking." },
      { title: "Turn on 2-step sign-in", body: "Each person adds an authenticator app or email codes." },
    ],
    benefits: [
      "Copilot only suggests what a person's role allows",
      "Email address changes confirmed with a code",
      "Data encrypted in transit",
      "App available in English, Hindi and Spanish",
    ],
    faqs: [
      { q: "Can I stop agents exporting contacts?", a: "Roles decide who can see and manage contacts. Operators work their chats without access to contact management unless you give it." },
      { q: "Which languages does the app support?", a: "The OmniConnect app is available in English, Hindi and Spanish. Each person can pick their own." },
    ],
    related: ["team-inbox", "ai-copilot", "whatsapp-business-api"],
  },
  {
    slug: "whatsapp-business-api",
    name: "WhatsApp Business API",
    icon: Code2,
    blurb: "Official API access in minutes, green-tick guidance and a developer-friendly REST API.",
    metaTitle: "Official WhatsApp Business API access",
    metaDescription:
      "Get official WhatsApp Business API access through OmniConnect's embedded signup. Green-tick verification help, a REST API with scoped keys and webhooks.",
    title: "Official WhatsApp Business API, live the same afternoon.",
    subtitle:
      "Use Meta's embedded signup to connect a number in minutes. We guide display-name approval and green-tick applications, then give you a clean REST API and webhooks.",
    visual: "api",
    stats: [
      { value: "Embedded signup", label: "connect a number without leaving OmniConnect" },
      { value: "REST API", label: "with scoped keys and webhooks" },
      { value: "No setup fee", label: "and no markup on Meta charges" },
    ],
    highlights: [
      { title: "Embedded signup", body: "Create or link your Meta Business account and number without leaving OmniConnect.", icon: BadgeCheck },
      { title: "Green-tick guidance", body: "We help you prepare an Official Business Account application.", icon: ShieldCheck },
      { title: "REST API and webhooks", body: "Send messages, manage contacts and receive events, with an API reference and request logs.", icon: Webhook },
      { title: "Throughput that scales", body: "Queueing and retries keep large sends flowing within Meta's limits.", icon: Gauge },
    ],
    steps: [
      { title: "Sign up to OmniConnect", body: "Create your workspace and start the embedded signup." },
      { title: "Verify your number", body: "Confirm ownership with a code and set your display name." },
      { title: "Start messaging", body: "Send from the inbox, campaigns, flows or your own code." },
    ],
    benefits: [
      "No setup fee and no markup on Meta charges",
      "API keys scoped by permission and IP",
      "Webhook delivery logs",
      "Template test sends to your own phone",
    ],
    faqs: [
      { q: "What is the difference between the WhatsApp Business app and the API?", a: "The app is built for one phone. The API supports many agents, automation, campaigns and integrations on one number, which is what OmniConnect is built on." },
      { q: "Can I keep my existing number?", a: "Yes. You can move a number used on the WhatsApp Business app, though its app chat history doesn't transfer." },
      { q: "How do I get the green tick?", a: "Meta grants Official Business Account status to notable brands. We help you gather press coverage and verification details for the application." },
    ],
    related: ["team-inbox", "campaigns", "security-roles"],
  },
];

export const getFeature = (slug: string) => features.find((f) => f.slug === slug);
export const featureSlugs = features.map((f) => f.slug);

/** How features are grouped on the /features index, the home grid and the menus. */
export const featureGroups: { id: string; title: string; lead: string; slugs: string[] }[] = [
  {
    id: "conversations",
    title: "Talk to customers",
    lead: "Every channel and every call, answered by your team from one place.",
    slugs: ["omnichannel-inbox", "team-inbox", "whatsapp-business-calling", "phone-voice"],
  },
  {
    id: "ai-automation",
    title: "AI and automation",
    lead: "Let software answer, route and follow up, and keep people for the conversations that need them.",
    slugs: ["whatsapp-chatbot", "ai-copilot", "no-code-chatbots", "automation", "comment-to-dm"],
  },
  {
    id: "growth",
    title: "Grow and sell",
    lead: "Reach the right people on the right channel, and take payment in the chat.",
    slugs: ["campaigns", "email-marketing", "ads-lead-generation", "commerce-payments"],
  },
  {
    id: "operations",
    title: "Run the business",
    lead: "Deals, bookings, reports and access control, sharing one customer record.",
    slugs: ["crm-pipeline", "bookings-calendar", "analytics", "security-roles", "whatsapp-business-api"],
  },
];

/** Smaller capabilities that don't have their own page, shown on the features index. */
export const alsoIncluded: string[] = [
  "WhatsApp groups",
  "Website chat widget",
  "Contact import from CSV or Excel",
  "Blocked contacts list",
  "Quick replies with attachments",
  "Message template library",
  "Template test sends",
  "AI copywriter",
  "Knowledge base from PDFs and web pages",
  "Storefront link and QR code",
  "UPI QR codes",
  "Scheduled email reports",
  "Browser and mobile notifications",
  "Public REST API and webhooks",
  "Help guides and support tickets",
  "App in English, Hindi and Spanish",
];

/** Slugs with their own route folder; the dynamic [slug] route serves the rest. */
export const dedicatedFeatureSlugs = [
  "team-inbox",
  "campaigns",
  "whatsapp-chatbot",
  "no-code-chatbots",
  "whatsapp-business-api",
  "whatsapp-business-calling",
];

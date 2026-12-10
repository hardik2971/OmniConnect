/** In-app guides. Plain, task-first copy; each article is a short list of steps or facts. */
export interface DocArticle {
  slug: string
  title: string
  summary: string
  module: string
  link?: { label: string; href: string }
  sections: { heading: string; body: string[] }[]
}

export const DOC_MODULES = [
  "Getting started", "Team inbox", "Contacts", "Campaigns", "Templates", "Automations", "Commerce", "Connectors", "Analytics", "Account",
] as const

export const DOCS: DocArticle[] = [
  {
    slug: "connect-whatsapp",
    module: "Getting started",
    title: "Connect your WhatsApp number",
    summary: "Link a WhatsApp Business Account so messages flow into OmniConnect.",
    link: { label: "Open WhatsApp channel", href: "/settings/channel" },
    sections: [
      {
        heading: "Before you start",
        body: [
          "You need a Meta Business account and a phone number that isn't registered on the WhatsApp app (or one you're ready to move).",
          "Only owners and administrators can connect or disconnect the number.",
        ],
      },
      {
        heading: "Steps",
        body: [
          "Go to Settings, then WhatsApp channel.",
          "Choose Connect with Meta and follow the popup, or paste your WhatsApp Business Account ID, phone number ID and a permanent access token.",
          "When the status turns Connected, send a message to your number from another phone; it appears in the team inbox within seconds.",
        ],
      },
    ],
  },
  {
    slug: "invite-team",
    module: "Getting started",
    title: "Invite your team and pick roles",
    summary: "Give each person access to just the parts of OmniConnect they need.",
    link: { label: "Open members", href: "/settings/team" },
    sections: [
      {
        heading: "Roles",
        body: [
          "Administrators can open everything. Operators work in the inbox. Broadcast managers run campaigns, template managers write templates, contact managers keep the contact list tidy.",
          "Developers manage API tokens and webhooks, billing managers handle the subscription, automation managers build chatbots and commerce flows, and dashboard viewers see reports.",
          "A member can hold several roles; they get the combined access.",
        ],
      },
      { heading: "Invite someone", body: ["Open Settings, then Members, and choose Invite member.", "They receive an email link to join the workspace. New people set a password; anyone who already has an OmniConnect account just accepts."] },
    ],
  },
  {
    slug: "inbox-basics",
    module: "Team inbox",
    title: "Working in the team inbox",
    summary: "Reply, assign, tag and solve conversations together.",
    link: { label: "Open the inbox", href: "/inbox" },
    sections: [
      {
        heading: "The 24-hour window",
        body: [
          "WhatsApp lets you send free-form replies for 24 hours after the customer's last message.",
          "After that, the composer switches to templates: pick an approved template to restart the conversation.",
        ],
      },
      {
        heading: "Staying organised",
        body: [
          "Assign a chat to yourself or a teammate so customers aren't answered twice.",
          "Add tags and private notes from the side panel; notes are never sent to the customer.",
          "Mark a chat Solved when you're done. It reopens automatically if the customer writes again.",
        ],
      },
      { heading: "Shortcuts", body: ["Type / in the composer to insert a canned response.", "Press Ctrl+K anywhere to jump to a page."] },
    ],
  },
  {
    slug: "import-contacts",
    module: "Contacts",
    title: "Import contacts from a spreadsheet",
    summary: "Bring in your customer list with names, numbers and attributes.",
    link: { label: "Import contacts", href: "/contacts/import" },
    sections: [
      {
        heading: "Prepare the file",
        body: [
          "Use a CSV with one row per contact. Include the phone number with its country code, for example +44 7700 900123.",
          "Extra columns can become contact attributes, like city or plan.",
        ],
      },
      { heading: "Consent", body: ["Only import people who agreed to hear from you on WhatsApp. Turn off campaigns for anyone who opted out."] },
    ],
  },
  {
    slug: "segments",
    module: "Contacts",
    title: "Build segments",
    summary: "Group contacts by tags, attributes and activity to target campaigns.",
    link: { label: "Open segments", href: "/contacts/segments" },
    sections: [{ heading: "How segments work", body: ["A segment is a saved set of rules. Its members update automatically as contacts change.", "Preview a segment to see how many contacts match before you save it."] }],
  },
  {
    slug: "first-campaign",
    module: "Campaigns",
    title: "Send your first campaign",
    summary: "Broadcast an approved template to a list or segment.",
    link: { label: "Create a campaign", href: "/campaigns/new" },
    sections: [
      {
        heading: "Steps",
        body: [
          "Pick the audience: everyone, a segment, tags or hand-picked contacts.",
          "Choose an approved template and fill in its variables.",
          "Send now or schedule it. Recipients and delivery status appear on the campaign's page.",
        ],
      },
      {
        heading: "Limits",
        body: ["Meta caps how many new people you can message per day based on your number's tier and quality rating. The Campaigns page shows how many new contacts you can still reach today."],
      },
    ],
  },
  {
    slug: "templates",
    module: "Templates",
    title: "Write templates that get approved",
    summary: "Message templates are reviewed by Meta before you can use them.",
    link: { label: "Create a template", href: "/campaigns/templates/new" },
    sections: [
      {
        heading: "Tips",
        body: [
          "Choose the right category: Marketing for promotions, Utility for updates about an order or account, Authentication for one-time codes.",
          "Give every variable an example so reviewers understand it.",
          "Avoid starting or ending the body with a variable, and keep promotional language out of Utility templates.",
        ],
      },
    ],
  },
  {
    slug: "chatbots",
    module: "Automations",
    title: "Build a chatbot",
    summary: "Answer common questions and qualify leads automatically.",
    link: { label: "Open chatbots", href: "/automations/chatbots" },
    sections: [
      {
        heading: "Building blocks",
        body: [
          "Start with a trigger, like a keyword or the first message from a new contact.",
          "Add messages, buttons and lists, then branch on what the customer picks.",
          "Hand over to a person at any point with an assignment step.",
        ],
      },
    ],
  },
  {
    slug: "rules-drips",
    module: "Automations",
    title: "Rules, drips and sequences",
    summary: "Automate follow-ups without writing code.",
    link: { label: "Open rules", href: "/automations" },
    sections: [
      { heading: "Rules", body: ["A rule watches for an event, such as a new tag or an incoming keyword, and runs actions like assigning or replying."] },
      { heading: "Drips and sequences", body: ["Drips send a series of templates over days. Sequences do the same but start when a contact meets a condition."] },
    ],
  },
  {
    slug: "commerce",
    module: "Commerce",
    title: "Sell on WhatsApp",
    summary: "Share products, take orders and collect payments in the chat.",
    link: { label: "Open catalog", href: "/commerce/catalog" },
    sections: [
      {
        heading: "Setup",
        body: [
          "Add products or connect your Meta catalog, then connect Razorpay or Creem under Connectors, then Integrations.",
          "Turn on order automations to send confirmations and shipping updates automatically.",
        ],
      },
    ],
  },
  {
    slug: "api-webhooks",
    module: "Connectors",
    title: "API tokens and webhooks",
    summary: "Connect OmniConnect to your own systems.",
    link: { label: "Open API access", href: "/connectors/api" },
    sections: [
      {
        heading: "API tokens",
        body: ["Create a token with only the scopes you need. It's shown once, so store it in a secrets manager.", "Send it as a Bearer token to the public API.", "To limit where a token works, add the IP addresses or CIDR ranges of your servers. Requests from any other address are refused."] },
      { heading: "Webhooks", body: ["Add an HTTPS endpoint and choose the events to receive. Each delivery is signed so you can verify it came from OmniConnect."] },
    ],
  },
  {
    slug: "reports",
    module: "Analytics",
    title: "Read your inbox analytics",
    summary: "Response times, volumes and per-member performance.",
    link: { label: "Open inbox analytics", href: "/analytics/inbox" },
    sections: [{ heading: "Key numbers", body: ["First response time is how long a customer waits for the first human reply.", "Resolution time runs from the first message until the chat is solved."] }],
  },
  {
    slug: "billing",
    module: "Account",
    title: "Plans and billing",
    summary: "Your plan, billing cycle, payment details and invoices.",
    link: { label: "Open billing", href: "/billing/your-plan" },
    sections: [{ heading: "Good to know", body: ["OmniConnect has one plan, Pro, billed monthly or yearly. The 14-day trial includes every feature.", "Switching between monthly and yearly takes effect when the current billing period ends; nothing is prorated.", "Invoices for every payment are under Billing, then Charges.", "WhatsApp conversation fees from Meta are separate from your plan and billed by Meta to your WhatsApp Business Account."] }],
  },
]

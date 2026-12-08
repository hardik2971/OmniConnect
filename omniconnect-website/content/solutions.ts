import type { LucideIcon } from "lucide-react";
import {
  LineChart,
  Briefcase,
  Headphones,
  ShoppingBag,
  GraduationCap,
  HeartPulse,
  Building2,
  Landmark,
  Plane,
} from "lucide-react";

export type SolutionPlay = { title: string; body: string; feature: string };

export type Solution = {
  slug: string;
  kind: "team" | "industry";
  name: string;
  icon: LucideIcon;
  blurb: string;
  metaTitle: string;
  metaDescription: string;
  title: string;
  subtitle: string;
  /** What hurts today, in the customer's words. */
  pains: string[];
  /** Concrete plays this team runs on OmniConnect. */
  plays: SolutionPlay[];
  outcomes: { value: number; suffix?: string; label: string }[];
  quote: { text: string; name: string; role: string; company: string };
  faqs: { q: string; a: string }[];
};

export const solutions: Solution[] = [
  {
    slug: "marketing",
    kind: "team",
    name: "Marketing",
    icon: LineChart,
    blurb: "Acquire leads from ads, nurture them in chat and re-engage past buyers.",
    metaTitle: "WhatsApp marketing platform for growth teams",
    metaDescription:
      "Run WhatsApp campaigns, Click-to-WhatsApp ads and automated nurture journeys. OmniConnect helps marketing teams turn conversations into measurable revenue.",
    title: "Marketing that starts conversations instead of chasing clicks.",
    subtitle:
      "Move your best campaigns to the channel customers check fifty times a day. Capture leads from ads, nurture them automatically and measure revenue per message.",
    pains: [
      "Email open rates keep sliding and promotions land in a tab nobody opens.",
      "Paid traffic bounces off landing pages before it ever talks to you.",
      "Past customers go quiet and there is no easy way to bring them back.",
    ],
    plays: [
      { title: "Ad clicks into chats", body: "Run Click-to-WhatsApp ads that open a qualifying flow, not a form.", feature: "click-to-whatsapp-ads" },
      { title: "Segmented broadcasts", body: "Send launches and offers to segments built from behaviour and purchase history.", feature: "campaigns" },
      { title: "Always-on journeys", body: "Welcome series, cart recovery and win-back messages that run themselves.", feature: "automation" },
      { title: "Instagram to WhatsApp", body: "Turn Reel comments into DMs and move warm leads to WhatsApp.", feature: "instagram-automation" },
    ],
    outcomes: [
      { value: 94, suffix: "%", label: "open rate on broadcasts" },
      { value: 31, suffix: "%", label: "lower cost per lead" },
      { value: 6, suffix: "x", label: "return on campaign spend" },
    ],
    quote: {
      text: "We moved our launch announcements from email to WhatsApp and sold out the first drop in four hours. The segment builder does what our old CRM couldn't.",
      name: "Ananya Rao",
      role: "Head of Growth",
      company: "Kesar & Co.",
    },
    faqs: [
      { q: "Can I import my existing contact list?", a: "Yes, as long as contacts have opted in to WhatsApp messages. Upload a CSV and record the opt-in source for each list." },
      { q: "How do I measure campaign revenue?", a: "Connect your store or pass order events via API. OmniConnect attributes orders to the campaign and template that drove them." },
    ],
  },
  {
    slug: "sales",
    kind: "team",
    name: "Sales",
    icon: Briefcase,
    blurb: "Qualify leads instantly, follow up on time and close deals in chat.",
    metaTitle: "WhatsApp for sales teams",
    metaDescription:
      "Qualify leads in seconds, route them to the right rep and automate follow-ups on WhatsApp. OmniConnect syncs every conversation with your CRM.",
    title: "Reply first, follow up always, close in the chat.",
    subtitle:
      "Leads that wait an hour go cold. OmniConnect qualifies them the moment they message, routes them to the right rep and makes sure no follow-up is forgotten.",
    pains: [
      "Leads come in at night and nobody answers until the morning.",
      "Reps use personal WhatsApp, so conversations leave when they do.",
      "The CRM never shows what was actually said to the customer.",
    ],
    plays: [
      { title: "Instant qualification", body: "A flow asks budget, timeline and need, then scores the lead.", feature: "no-code-chatbots" },
      { title: "Round-robin routing", body: "Hot leads go to the next available rep, by territory or product.", feature: "team-inbox" },
      { title: "Follow-up reminders", body: "Automatic nudges when a lead hasn't replied in two days.", feature: "automation" },
      { title: "Call from the thread", body: "Escalate to a WhatsApp voice call when a deal needs it.", feature: "whatsapp-business-calling" },
    ],
    outcomes: [
      { value: 3, suffix: "x", label: "faster first response" },
      { value: 27, suffix: "%", label: "more meetings booked" },
      { value: 100, suffix: "%", label: "of chats logged to CRM" },
    ],
    quote: {
      text: "Our reps stopped using personal phones. Every lead is now assigned in seconds and HubSpot shows the whole conversation, so handovers actually work.",
      name: "Rohan Mehta",
      role: "VP Sales",
      company: "Northwind Realty",
    },
    faqs: [
      { q: "Which CRMs does OmniConnect sync with?", a: "HubSpot, Salesforce, Zoho CRM, LeadSquared and Pipedrive, plus any CRM via webhooks and the API." },
      { q: "Can managers see reps' conversations?", a: "Yes. Managers can view, reassign and coach on any chat in their team, with full history kept on the company account." },
    ],
  },
  {
    slug: "support",
    kind: "team",
    name: "Support",
    icon: Headphones,
    blurb: "Resolve more questions automatically and answer the rest faster.",
    metaTitle: "WhatsApp customer support software",
    metaDescription:
      "Deflect repetitive questions with an AI agent, route the rest to the right team and hit your SLAs. OmniConnect turns WhatsApp into a calm, measurable support channel.",
    title: "Support on WhatsApp, without the queue.",
    subtitle:
      "Let an AI agent answer order-status and policy questions instantly. Everything else reaches the right specialist with context, and your SLAs stay green.",
    pains: [
      "The same five questions take up most of the team's day.",
      "Customers wait on hold or in email queues for answers they need now.",
      "Nobody can tell which chats are about to breach the SLA.",
    ],
    plays: [
      { title: "AI first response", body: "Answer order status, returns and FAQs instantly, any time of day.", feature: "whatsapp-chatbot" },
      { title: "Skill-based routing", body: "Send billing, technical and returns chats to the right specialists.", feature: "team-inbox" },
      { title: "Proactive updates", body: "Shipping and outage messages that stop tickets before they start.", feature: "automation" },
      { title: "Voice when needed", body: "Switch to a WhatsApp call for issues that are faster to talk through.", feature: "whatsapp-business-calling" },
    ],
    outcomes: [
      { value: 68, suffix: "%", label: "of queries resolved by AI" },
      { value: 2, suffix: " min", label: "median first response" },
      { value: 4.8, suffix: "/5", label: "average CSAT" },
    ],
    quote: {
      text: "Two-thirds of our chats are now answered by the AI agent, and the ones it hands over come with a summary. Our team finally has time for the hard tickets.",
      name: "Farah Siddiqui",
      role: "Customer Experience Lead",
      company: "Bloom Pharmacy",
    },
    faqs: [
      { q: "Can we keep our helpdesk?", a: "Yes. OmniConnect integrates with Freshdesk and Zendesk, or you can run support entirely from the OmniConnect inbox." },
      { q: "How do CSAT surveys work?", a: "When a chat is closed, customers get a one-tap rating. Results appear by agent and team in reports." },
    ],
  },
  {
    slug: "ecommerce",
    kind: "industry",
    name: "E-commerce & D2C",
    icon: ShoppingBag,
    blurb: "Recover carts, confirm COD orders and sell from the chat.",
    metaTitle: "WhatsApp for e-commerce and D2C brands",
    metaDescription:
      "Recover abandoned carts, confirm COD orders, send order updates and sell with catalogues and in-chat payments on WhatsApp with OmniConnect.",
    title: "Your storefront, open in every customer's favourite app.",
    subtitle:
      "Connect Shopify or WooCommerce and let WhatsApp handle cart recovery, COD confirmation, order updates and repeat purchases.",
    pains: ["Carts are abandoned and recovery emails go unread.", "Cash-on-delivery orders get refused at the door.", "Where-is-my-order questions flood support."],
    plays: [
      { title: "Cart recovery", body: "A reminder with the exact items and a one-tap checkout link.", feature: "automation" },
      { title: "COD to prepaid", body: "Confirm COD orders and offer a small discount to pay now via UPI.", feature: "commerce-payments" },
      { title: "Order tracking bot", body: "Customers check status any time without waiting for an agent.", feature: "whatsapp-chatbot" },
    ],
    outcomes: [
      { value: 18, suffix: "%", label: "of abandoned carts recovered" },
      { value: 40, suffix: "%", label: "of COD orders converted to prepaid" },
      { value: 35, suffix: "%", label: "fewer WISMO tickets" },
    ],
    quote: { text: "Cart recovery on WhatsApp brings back nearly one in five abandoned checkouts. Email never got close.", name: "Kabir Anand", role: "Founder", company: "Loomcraft" },
    faqs: [{ q: "Does it work with Shopify?", a: "Yes. Install the OmniConnect Shopify app to sync products, orders and customers in a few clicks." }],
  },
  {
    slug: "education",
    kind: "industry",
    name: "Education",
    icon: GraduationCap,
    blurb: "Convert enquiries into admissions and keep students engaged.",
    metaTitle: "WhatsApp for education and edtech",
    metaDescription:
      "Answer admission enquiries instantly, nurture applicants, send class reminders and collect fees on WhatsApp with OmniConnect.",
    title: "From first enquiry to enrolled, on the app students already use.",
    subtitle:
      "Qualify course enquiries around the clock, share brochures, book counselling calls and send fee and class reminders automatically.",
    pains: ["Enquiries spike after ads and counsellors can't keep up.", "Applicants go quiet between enquiry and enrolment.", "Class and fee reminders get missed."],
    plays: [
      { title: "Course finder bot", body: "Recommend programmes by interest and budget, then book a counsellor.", feature: "no-code-chatbots" },
      { title: "Applicant nurture", body: "Timed messages with brochures, alumni stories and deadlines.", feature: "campaigns" },
      { title: "Fee collection", body: "Instalment reminders with UPI payment links.", feature: "commerce-payments" },
    ],
    outcomes: [
      { value: 2.4, suffix: "x", label: "more counselling sessions booked" },
      { value: 22, suffix: "%", label: "higher enrolment rate" },
      { value: 90, suffix: "%", label: "on-time fee payments" },
    ],
    quote: { text: "Our counsellors now speak only to qualified applicants. The bot handles the first round, day or night.", name: "Meera Iyer", role: "Admissions Director", company: "Skyline Academy" },
    faqs: [{ q: "Can parents and students be messaged separately?", a: "Yes. Store both contacts with a relationship field and target each in campaigns and workflows." }],
  },
  {
    slug: "healthcare",
    kind: "industry",
    name: "Healthcare",
    icon: HeartPulse,
    blurb: "Appointment booking, reminders and reports, delivered privately.",
    metaTitle: "WhatsApp for clinics and healthcare providers",
    metaDescription:
      "Let patients book appointments, receive reminders and lab reports, and reach your front desk on WhatsApp, with role-based access and audit logs.",
    title: "Fewer no-shows, calmer front desks.",
    subtitle:
      "Patients book and reschedule on WhatsApp, get reminders the day before and receive reports securely, while your staff handles exceptions.",
    pains: ["Phone lines are busy and patients give up.", "No-shows waste clinician time.", "Sharing reports by email is slow and unreliable."],
    plays: [
      { title: "Self-serve booking", body: "Pick a doctor, a date and a slot in a native WhatsApp form.", feature: "no-code-chatbots" },
      { title: "Smart reminders", body: "Day-before reminders with confirm and reschedule buttons.", feature: "automation" },
      { title: "Front-desk inbox", body: "Staff answer questions with patient context and private notes.", feature: "team-inbox" },
    ],
    outcomes: [
      { value: 38, suffix: "%", label: "fewer no-shows" },
      { value: 50, suffix: "%", label: "fewer inbound calls" },
      { value: 4.9, suffix: "/5", label: "patient satisfaction" },
    ],
    quote: { text: "Reminders with a reschedule button cut our no-shows by more than a third in the first month.", name: "Dr. Arjun Nair", role: "Medical Director", company: "CareFirst Clinics" },
    faqs: [{ q: "How is patient data protected?", a: "Data is encrypted in transit and at rest, access is role-based and every view of a conversation is written to an audit log." }],
  },
  {
    slug: "real-estate",
    kind: "industry",
    name: "Real estate",
    icon: Building2,
    blurb: "Qualify property leads and book site visits automatically.",
    metaTitle: "WhatsApp for real estate developers and brokers",
    metaDescription:
      "Capture property leads from ads, share brochures and virtual tours, qualify buyers and book site visits on WhatsApp with OmniConnect.",
    title: "Qualified buyers, booked site visits, no missed leads.",
    subtitle:
      "Every portal and ad enquiry gets an instant reply with brochures and floor plans, a few qualifying questions and a site-visit slot.",
    pains: ["Portal leads are shared with five other brokers.", "Sales teams spend hours on unqualified enquiries.", "Site visits are booked by phone tag."],
    plays: [
      { title: "Instant brochure", body: "Send floor plans and a virtual tour the moment a lead arrives.", feature: "click-to-whatsapp-ads" },
      { title: "Buyer qualification", body: "Budget, configuration and timeline captured with buttons.", feature: "no-code-chatbots" },
      { title: "Site-visit booking", body: "Pick a slot and get a reminder with directions.", feature: "automation" },
    ],
    outcomes: [
      { value: 45, suffix: "%", label: "more site visits" },
      { value: 60, suffix: "%", label: "less time on unqualified leads" },
      { value: 1, suffix: " min", label: "average first reply" },
    ],
    quote: { text: "We reply to every portal lead in under a minute now. Site visits are up almost half.", name: "Rohan Mehta", role: "VP Sales", company: "Northwind Realty" },
    faqs: [{ q: "Can leads from property portals flow in?", a: "Yes. Use our webhook or Zapier integration to start a WhatsApp conversation for each portal lead." }],
  },
  {
    slug: "financial-services",
    kind: "industry",
    name: "Financial services",
    icon: Landmark,
    blurb: "Onboarding, reminders and service requests with audit trails.",
    metaTitle: "WhatsApp for banks, NBFCs and insurers",
    metaDescription:
      "Use WhatsApp for loan onboarding, EMI and renewal reminders and service requests, with role-based access, audit logs and data residency controls.",
    title: "Trusted service on the channel customers already trust.",
    subtitle:
      "Guide applicants through onboarding, send EMI and premium reminders with payment links, and resolve service requests with full audit trails.",
    pains: ["Applications drop off halfway through onboarding.", "Missed EMI and renewal reminders hurt collections.", "Compliance needs a record of every interaction."],
    plays: [
      { title: "Guided onboarding", body: "Collect documents and details step by step in chat.", feature: "no-code-chatbots" },
      { title: "Payment reminders", body: "EMI and premium reminders with UPI links and receipts.", feature: "commerce-payments" },
      { title: "Service desk", body: "Statement requests and updates routed to the right team.", feature: "team-inbox" },
    ],
    outcomes: [
      { value: 33, suffix: "%", label: "higher application completion" },
      { value: 21, suffix: "%", label: "better on-time collections" },
      { value: 100, suffix: "%", label: "of conversations audit-logged" },
    ],
    quote: { text: "Renewal reminders with a payment link moved our on-time collections by over twenty percent.", name: "Neha Kapoor", role: "Head of Digital", company: "Suraksha Finserv" },
    faqs: [{ q: "Where is data stored?", a: "Data is hosted in India by default, with options for other regions on Enterprise plans." }],
  },
  {
    slug: "travel",
    kind: "industry",
    name: "Travel & hospitality",
    icon: Plane,
    blurb: "Bookings, itineraries and concierge service in one thread.",
    metaTitle: "WhatsApp for travel and hospitality",
    metaDescription:
      "Share itineraries, send booking confirmations and check-in details, and offer concierge support on WhatsApp with OmniConnect.",
    title: "The whole trip, in one conversation.",
    subtitle:
      "Confirmations, itineraries, check-in reminders and concierge requests all happen on WhatsApp, so travellers never dig through email again.",
    pains: ["Travellers can't find booking details when they need them.", "Front desks juggle calls, email and walk-ins.", "Upsells are offered at the wrong moment."],
    plays: [
      { title: "Itinerary updates", body: "Confirmations and reminders triggered from your booking system.", feature: "automation" },
      { title: "Concierge inbox", body: "Room service, transfers and requests handled by the right team.", feature: "team-inbox" },
      { title: "Timely upsells", body: "Offer upgrades and experiences before arrival.", feature: "campaigns" },
    ],
    outcomes: [
      { value: 30, suffix: "%", label: "more upsell revenue" },
      { value: 45, suffix: "%", label: "fewer front-desk calls" },
      { value: 4.7, suffix: "/5", label: "guest rating for chat support" },
    ],
    quote: { text: "Guests message us for everything now, from late check-out to airport cabs. Our team handles twice the requests with the same staff.", name: "Vikram Shetty", role: "General Manager", company: "Coastline Resorts" },
    faqs: [{ q: "Can we connect our PMS or booking engine?", a: "Yes, through webhooks, Zapier or Make, or directly via the OmniConnect API." }],
  },
];

export const getSolution = (slug: string) => solutions.find((s) => s.slug === slug);
export const solutionSlugs = solutions.map((s) => s.slug);
export const teamSolutions = solutions.filter((s) => s.kind === "team");
export const industrySolutions = solutions.filter((s) => s.kind === "industry");

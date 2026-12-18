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
  /** Short, non-numeric outcomes the plays aim for. Never invented metrics. */
  outcomes: { value: string; label: string }[];
  faqs: { q: string; a: string }[];
};

export const solutions: Solution[] = [
  {
    slug: "marketing",
    kind: "team",
    name: "Marketing",
    icon: LineChart,
    blurb: "Capture leads in chat, nurture them automatically and re-engage past buyers.",
    metaTitle: "WhatsApp marketing platform for growth teams",
    metaDescription:
      "Run click-to-WhatsApp ads, comment-to-DM, multi-channel campaigns, email and automated nurture journeys. OmniConnect helps marketing teams turn conversations into results.",
    title: "Marketing that starts conversations instead of chasing clicks.",
    subtitle:
      "Move your best campaigns to the channel customers check fifty times a day. Capture leads in chat, nurture them automatically and see what every campaign delivered, read and clicked.",
    pains: [
      "Email open rates keep sliding and promotions land in a tab nobody opens.",
      "Ad clicks and post comments never turn into a real conversation.",
      "Past customers go quiet and there is no easy way to bring them back.",
    ],
    plays: [
      { title: "Ads that open a chat", body: "Build click-to-WhatsApp, Messenger or Instagram ads and lead ads, targeted by interests, cities and saved audiences.", feature: "ads-lead-generation" },
      { title: "Comments into conversations", body: "Reply to Instagram and Facebook comments automatically and continue in a private message.", feature: "comment-to-dm" },
      { title: "Campaigns on every channel", body: "Send on WhatsApp first and fall back to SMS or email for people WhatsApp couldn't reach.", feature: "campaigns" },
      { title: "Email that matches your chats", body: "Design email templates and send campaigns to the same segments, with one-click unsubscribe.", feature: "email-marketing" },
      { title: "Chats instead of forms", body: "QR codes and click-to-chat links open a qualifying flow, not a form.", feature: "no-code-chatbots" },
      { title: "Always-on journeys", body: "Welcome series, cart recovery and win-back messages that run themselves.", feature: "automation" },
    ],
    outcomes: [
      { value: "Leads in chat", label: "from ads, comments and QR codes" },
      { value: "Targeted sends", label: "to segments, not everyone" },
      { value: "Journeys", label: "that follow up on their own" },
    ],
    faqs: [
      { q: "Can I import my existing contact list?", a: "Yes, as long as contacts have opted in to WhatsApp messages. Upload a CSV or Excel file and record the opt-in source for each list." },
      { q: "How do I measure a campaign?", a: "Every campaign report shows sent, delivered, read and failed, split by channel, with a per-recipient list. Replies land in the team inbox." },
      { q: "Do I need my own Meta ad account?", a: "Yes. OmniConnect builds the campaign in your ad account, and Meta bills ad spend to you directly." },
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
      "Qualify leads in seconds, route them to the right rep, call with one click and track deals on a pipeline. OmniConnect syncs with HubSpot, Salesforce and Zoho CRM.",
    title: "Reply first, follow up always, close in the chat.",
    subtitle:
      "Leads that wait an hour go cold. OmniConnect qualifies them the moment they message, routes them to the right rep and makes sure no follow-up is forgotten.",
    pains: [
      "Leads come in at night and nobody answers until the morning.",
      "Reps use personal WhatsApp, so conversations leave when they do.",
      "The CRM never shows what was actually said to the customer.",
    ],
    plays: [
      { title: "Instant qualification", body: "A flow or the AI agent asks budget, timeline and need the moment a lead writes.", feature: "no-code-chatbots" },
      { title: "Round-robin routing", body: "Hot leads go to the next available rep, on the channels each rep works.", feature: "team-inbox" },
      { title: "A pipeline next to the chat", body: "Move deals across your stages and keep HubSpot, Salesforce or Zoho CRM in sync.", feature: "crm-pipeline" },
      { title: "Click-to-call from your phone", body: "Press call and your phone rings first, then the lead sees your business number. Works with Exotel.", feature: "phone-voice" },
      { title: "Follow-up when leads go quiet", body: "An automatic nudge when a lead hasn't replied, cancelled the moment they do.", feature: "automation" },
      { title: "Book the meeting", body: "Share a booking link and the meeting lands in the rep's Google Calendar.", feature: "bookings-calendar" },
    ],
    outcomes: [
      { value: "Faster first replies", label: "a bot answers the moment leads message" },
      { value: "Clear owners", label: "every lead assigned to a rep" },
      { value: "CRM in sync", label: "HubSpot, Salesforce or Zoho CRM" },
    ],
    faqs: [
      { q: "Which CRMs does OmniConnect sync with?", a: "HubSpot, Salesforce and Zoho CRM, each with field mapping. Pipelines and deals are also built in, and other systems can connect through the REST API." },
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
      "Answer repeat questions with an AI agent on chat and phone, route the rest by channel and team, and track first response times across WhatsApp, Instagram, Messenger, email and more.",
    title: "Support on WhatsApp, without the queue.",
    subtitle:
      "Let an AI agent answer order-status and policy questions instantly, on every channel. Everything else reaches the right specialist with context, and reports show how quickly each team responds.",
    pains: [
      "The same five questions take up most of the team's day.",
      "Customers wait on hold or in email queues for answers they need now.",
      "Nobody can tell who owns a chat or how long customers wait for a first reply.",
    ],
    plays: [
      { title: "AI first response", body: "Answer order status, returns and FAQs instantly from your knowledge base, any time of day.", feature: "whatsapp-chatbot" },
      { title: "Channel routing", body: "Give each teammate the channels they handle, and route chats to the right specialists.", feature: "omnichannel-inbox" },
      { title: "Quick replies and suggestions", body: "Saved answers per channel with attachments, and AI-suggested replies to edit and send.", feature: "team-inbox" },
      { title: "A phone line that answers itself", body: "A phone menu or AI voice bot handles common calls and transfers the rest.", feature: "phone-voice" },
      { title: "Proactive updates", body: "Shipping and order messages that stop questions before they start.", feature: "automation" },
      { title: "Voice when needed", body: "Switch to a WhatsApp call for issues that are faster to talk through.", feature: "whatsapp-business-calling" },
    ],
    outcomes: [
      { value: "Fewer repeat questions", label: "answered by the AI agent" },
      { value: "Right specialist", label: "chats routed to the right team" },
      { value: "Visible response times", label: "first response by agent and team" },
    ],
    faqs: [
      { q: "Can we connect our own systems?", a: "Yes. Webhooks and the public REST API let you sync conversations and contacts with your own tools, or you can run support entirely from the OmniConnect inbox." },
      { q: "How do we measure how quickly the team responds?", a: "Inbox reports show average first response time and resolution time by agent and team. Business hours and away messages set expectations when nobody is online." },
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
      "Recover abandoned carts, confirm COD orders, fulfil Shopify orders, send discount codes and sell with catalogues and in-chat payments on WhatsApp with OmniConnect.",
    title: "Your storefront, open in every customer's favourite app.",
    subtitle:
      "Connect Shopify or WooCommerce and let WhatsApp handle cart recovery, COD confirmation, order updates, discounts and repeat purchases.",
    pains: ["Carts are abandoned and recovery emails go unread.", "Cash-on-delivery orders get refused at the door.", "Where-is-my-order questions flood support."],
    plays: [
      { title: "Abandoned cart recovery", body: "A reminder with the items left behind and a link back to checkout, with a recovery report.", feature: "commerce-payments" },
      { title: "COD confirmation", body: "Confirm cash-on-delivery orders in the chat and send a discount code to pay now.", feature: "automation" },
      { title: "Fulfil and update", body: "Mark Shopify orders fulfilled with tracking and let customers know on WhatsApp.", feature: "commerce-payments" },
      { title: "Order questions, answered", body: "The AI agent answers delivery and return questions from your policies.", feature: "whatsapp-chatbot" },
    ],
    outcomes: [
      { value: "Recovered carts", label: "reminders that link back to checkout" },
      { value: "Prepaid nudges", label: "a pay-now option for COD orders" },
      { value: "Self-serve tracking", label: "order status without an agent" },
    ],
    faqs: [
      { q: "Does it work with Shopify and WooCommerce?", a: "Yes. Connect Shopify for orders, abandoned carts, fulfilment and discount codes, or WooCommerce for orders and order messages." },
      { q: "Can I run Instagram comment campaigns for launches?", a: "Yes. Comment to DM replies to comments on your posts and sends the product link in a private message." },
    ],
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
      { title: "Lead ads for admissions", body: "Collect enquiries with Instant Forms on Facebook and Instagram, then follow up on WhatsApp.", feature: "ads-lead-generation" },
    ],
    outcomes: [
      { value: "Round-the-clock replies", label: "for every course enquiry" },
      { value: "Qualified applicants", label: "before a counsellor steps in" },
      { value: "Fee reminders", label: "with a payment link attached" },
    ],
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
      "Let patients book appointments, receive reminders and lab reports, and reach your front desk on WhatsApp, with role-based access for your team.",
    title: "Fewer no-shows, calmer front desks.",
    subtitle:
      "Patients book and reschedule on WhatsApp, get reminders the day before and receive reports securely, while your staff handles exceptions.",
    pains: ["Phone lines are busy and patients give up.", "No-shows waste clinician time.", "Sharing reports by email is slow and unreliable."],
    plays: [
      { title: "Self-serve booking", body: "Share a booking link. Patients pick a free slot and it lands in the doctor's Google Calendar.", feature: "bookings-calendar" },
      { title: "Smart reminders", body: "Day-before reminders with confirm and reschedule buttons.", feature: "automation" },
      { title: "Front-desk inbox", body: "Staff answer questions with patient context and private notes.", feature: "team-inbox" },
      { title: "A phone menu for the clinic", body: "Press 1 for appointments, 2 for reports, with voicemail after hours.", feature: "phone-voice" },
    ],
    outcomes: [
      { value: "Timely reminders", label: "with confirm and reschedule buttons" },
      { value: "Calmer phone lines", label: "patients self-serve in chat" },
      { value: "Shared front desk", label: "one inbox with notes and context" },
    ],
    faqs: [{ q: "How is patient data protected?", a: "Data is encrypted in transit, access is role-based, and phone numbers can be masked from agents who don't need them." }],
  },
  {
    slug: "real-estate",
    kind: "industry",
    name: "Real estate",
    icon: Building2,
    blurb: "Qualify property leads and book site visits automatically.",
    metaTitle: "WhatsApp for real estate developers and brokers",
    metaDescription:
      "Reply to property enquiries instantly, share brochures and virtual tours, qualify buyers and book site visits on WhatsApp with OmniConnect.",
    title: "Qualified buyers, booked site visits, no missed leads.",
    subtitle:
      "Every enquiry gets an instant reply with brochures and floor plans, a few qualifying questions and a site-visit slot.",
    pains: ["Portal leads are shared with five other brokers.", "Sales teams spend hours on unqualified enquiries.", "Site visits are booked by phone tag."],
    plays: [
      { title: "Instant brochure", body: "Send floor plans and a virtual tour the moment a lead arrives.", feature: "automation" },
      { title: "Buyer qualification", body: "Budget, configuration and timeline captured with buttons.", feature: "whatsapp-chatbot" },
      { title: "Site-visit bookings", body: "Share a booking link and the visit lands in the agent's Google Calendar.", feature: "bookings-calendar" },
      { title: "Property ads that start chats", body: "Click-to-WhatsApp and lead ads targeted by city and radius, with leads synced in.", feature: "ads-lead-generation" },
    ],
    outcomes: [
      { value: "Instant replies", label: "to every property enquiry" },
      { value: "Qualified buyers", label: "budget and timeline captured up front" },
      { value: "Site visits requested", label: "in a WhatsApp form, not phone tag" },
    ],
    faqs: [{ q: "Can leads from property portals flow in?", a: "Yes. Push each portal lead to the OmniConnect REST API to create the contact and start a WhatsApp conversation with an approved template. Meta lead ads sync in on their own." }],
  },
  {
    slug: "financial-services",
    kind: "industry",
    name: "Financial services",
    icon: Landmark,
    blurb: "Onboarding, reminders and service requests with audit trails.",
    metaTitle: "WhatsApp for banks, NBFCs and insurers",
    metaDescription:
      "Use WhatsApp for loan onboarding, EMI and renewal reminders and service requests, with role-based access and phone-number masking.",
    title: "Trusted service on the channel customers already trust.",
    subtitle:
      "Guide applicants through onboarding, send EMI and premium reminders with payment links, and resolve service requests with full audit trails.",
    pains: ["Applications drop off halfway through onboarding.", "Missed EMI and renewal reminders hurt collections.", "Compliance needs a record of every interaction."],
    plays: [
      { title: "Guided onboarding", body: "Collect documents and details step by step in chat.", feature: "no-code-chatbots" },
      { title: "Payment reminders", body: "EMI and premium reminders with UPI links and receipts.", feature: "commerce-payments" },
      { title: "Service desk", body: "Statement requests and updates routed to the right team.", feature: "team-inbox" },
      { title: "Controlled access", body: "Roles, channel access, masked numbers and 2-step sign-in for every teammate.", feature: "security-roles" },
    ],
    outcomes: [
      { value: "Guided onboarding", label: "step by step in the chat" },
      { value: "Timely reminders", label: "with a payment link attached" },
      { value: "Controlled access", label: "roles and phone-number masking" },
    ],
    faqs: [{ q: "How is access controlled?", a: "Roles decide what each person can see and do, channel access limits which chats they see, customer numbers can be masked, sign-in can require a second step, and API keys can be limited to allowed IPs." }],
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
      { title: "Guests on any channel", body: "Answer WhatsApp, Instagram, Messenger and email from the same inbox.", feature: "omnichannel-inbox" },
    ],
    outcomes: [
      { value: "Trip details", label: "in one WhatsApp thread" },
      { value: "Concierge inbox", label: "requests routed to the right desk" },
      { value: "Timely offers", label: "upgrades sent before arrival" },
    ],
    faqs: [{ q: "Can we connect our PMS or booking engine?", a: "Yes, through the OmniConnect REST API and webhooks." }],
  },
];

export const getSolution = (slug: string) => solutions.find((s) => s.slug === slug);
export const solutionSlugs = solutions.map((s) => s.slug);
export const teamSolutions = solutions.filter((s) => s.kind === "team");
export const industrySolutions = solutions.filter((s) => s.kind === "industry");

import type { LucideIcon } from "lucide-react";
import { ShoppingBag, CalendarCheck, PackageSearch, UserPlus, HelpCircle, Star, RefreshCcw, CreditCard, GraduationCap } from "lucide-react";

/* ---------- Customer stories ---------- */

export type CustomerStory = {
  company: string;
  industry: string;
  headline: string;
  summary: string;
  metrics: { value: string; label: string }[];
  quote: string;
  person: string;
  role: string;
  /** Monogram tile colour. */
  color: string;
};

export const customerStories: CustomerStory[] = [
  {
    company: "Loomcraft",
    industry: "D2C fashion",
    headline: "Moved 40% of COD orders to prepaid",
    summary: "A COD confirmation flow with a one-tap UPI option cut refused deliveries and improved cash flow.",
    metrics: [{ value: "40%", label: "COD to prepaid" }, { value: "52%", label: "fewer refused parcels" }],
    quote: "Four in ten COD customers pay upfront when it is one tap away.",
    person: "Kabir Anand",
    role: "Founder",
    color: "#0b8a68",
  },
  {
    company: "Northwind Realty",
    industry: "Real estate",
    headline: "45% more site visits from the same ad budget",
    summary: "Click-to-WhatsApp ads with a qualifying flow replaced landing pages and phone tag.",
    metrics: [{ value: "45%", label: "more site visits" }, { value: "< 1 min", label: "first reply" }],
    quote: "We reply to every lead in under a minute, even on Sunday nights.",
    person: "Rohan Mehta",
    role: "VP Sales",
    color: "#6d4aff",
  },
  {
    company: "Bloom Pharmacy",
    industry: "Healthcare retail",
    headline: "68% of support chats resolved by AI",
    summary: "An AI agent trained on product and policy content now answers most questions instantly.",
    metrics: [{ value: "68%", label: "AI resolution" }, { value: "4.8/5", label: "CSAT" }],
    quote: "Our team finally has time for the conversations that need a pharmacist.",
    person: "Farah Siddiqui",
    role: "CX Lead",
    color: "#0c5246",
  },
  {
    company: "Skyline Academy",
    industry: "Education",
    headline: "2.4x more counselling sessions booked",
    summary: "A course-finder bot qualifies enquiries overnight and books counsellor slots automatically.",
    metrics: [{ value: "2.4x", label: "sessions booked" }, { value: "22%", label: "higher enrolment" }],
    quote: "Counsellors now speak only with applicants who are ready.",
    person: "Meera Iyer",
    role: "Admissions Director",
    color: "#2fc596",
  },
  {
    company: "Kesar & Co.",
    industry: "Gourmet foods",
    headline: "Sold out a launch in four hours",
    summary: "Segmented WhatsApp broadcasts replaced email for product drops and festive campaigns.",
    metrics: [{ value: "94%", label: "open rate" }, { value: "6x", label: "campaign ROI" }],
    quote: "The segment builder does what our old CRM couldn't.",
    person: "Ananya Rao",
    role: "Head of Growth",
    color: "#5534f0",
  },
  {
    company: "Coastline Resorts",
    industry: "Hospitality",
    headline: "Twice the guest requests, same team",
    summary: "A concierge inbox routes requests from cabs to late check-out to the right desk.",
    metrics: [{ value: "2x", label: "requests handled" }, { value: "30%", label: "more upsell revenue" }],
    quote: "Guests message us for everything now, and nothing gets lost.",
    person: "Vikram Shetty",
    role: "General Manager",
    color: "#083c35",
  },
];

/* ---------- Chatbot templates ---------- */

export type ChatbotTemplate = {
  name: string;
  category: "Sales" | "Support" | "Commerce" | "Education";
  description: string;
  blocks: number;
  icon: LucideIcon;
};

export const chatbotTemplates: ChatbotTemplate[] = [
  { name: "Lead qualification", category: "Sales", description: "Ask budget, timeline and need with buttons, score the lead and route hot ones to sales.", blocks: 9, icon: UserPlus },
  { name: "Appointment booking", category: "Support", description: "Show available slots, confirm the booking and send a reminder the day before.", blocks: 11, icon: CalendarCheck },
  { name: "Order tracking", category: "Commerce", description: "Look up an order by phone or order ID and return live shipping status.", blocks: 6, icon: PackageSearch },
  { name: "Product finder", category: "Commerce", description: "Recommend products from your catalogue based on a few quick questions.", blocks: 12, icon: ShoppingBag },
  { name: "FAQ assistant", category: "Support", description: "Answer common questions from a menu, with handoff to an agent at any point.", blocks: 8, icon: HelpCircle },
  { name: "Review collection", category: "Commerce", description: "Ask for a rating after delivery and route unhappy customers to support.", blocks: 7, icon: Star },
  { name: "COD confirmation", category: "Commerce", description: "Confirm cash-on-delivery orders and offer a prepaid discount via UPI.", blocks: 8, icon: RefreshCcw },
  { name: "Payment reminder", category: "Sales", description: "Send due-date reminders with a payment link and a receipt on success.", blocks: 6, icon: CreditCard },
  { name: "Course enquiry", category: "Education", description: "Match applicants to programmes and book a counselling call.", blocks: 10, icon: GraduationCap },
];

/* ---------- Ebooks ---------- */

export type Ebook = { title: string; description: string; pages: number; topic: string; color: string };

export const ebooks: Ebook[] = [
  { title: "The WhatsApp Marketing Handbook", description: "Opt-in strategies, template copy that gets approved, and a 30-day campaign calendar.", pages: 42, topic: "Marketing", color: "#0b8a68" },
  { title: "Conversational Commerce in India", description: "Cart recovery, COD conversion and in-chat payments, with benchmarks from 200 brands.", pages: 36, topic: "Commerce", color: "#6d4aff" },
  { title: "Designing Chatbots People Like", description: "Flow patterns, button copy and handoff rules from thousands of live bots.", pages: 28, topic: "Automation", color: "#0c5246" },
  { title: "Support Teams on WhatsApp", description: "SLAs, staffing models and AI deflection targets for growing support teams.", pages: 31, topic: "Support", color: "#2fc596" },
];

/* ---------- Careers ---------- */

export const openRoles = [
  { title: "Senior Frontend Engineer", team: "Engineering", location: "Bengaluru or remote (India)", type: "Full-time" },
  { title: "Backend Engineer, Messaging", team: "Engineering", location: "Bengaluru", type: "Full-time" },
  { title: "Product Designer", team: "Design", location: "Bengaluru or remote (India)", type: "Full-time" },
  { title: "Account Executive, Mid-market", team: "Sales", location: "Mumbai", type: "Full-time" },
  { title: "Customer Success Manager", team: "Customer Success", location: "Bengaluru", type: "Full-time" },
  { title: "Content Marketer", team: "Marketing", location: "Remote (India)", type: "Full-time" },
];

export const careerPerks = [
  { title: "Health cover for your family", body: "Medical insurance for you, your partner, children and parents." },
  { title: "Flexible hours", body: "Core hours from 11am to 4pm. The rest is up to you." },
  { title: "Learning budget", body: "₹50,000 a year for courses, books and conferences." },
  { title: "Ownership", body: "Meaningful ESOPs for every full-time team member." },
];

/* ---------- About ---------- */

export const companyValues = [
  { title: "Customers talk, we listen", body: "Every roadmap decision starts with a conversation with someone who uses OmniConnect every day." },
  { title: "Respect the inbox", body: "We build tools that make messages more useful, never more frequent. Opt-in and quality come first." },
  { title: "Small team, high trust", body: "We write things down, decide quickly and give each other the context to act alone." },
];

/** Company history: a true sequence, so it is numbered by year. */
export const milestones = [
  { year: "2023", text: "Started as a shared inbox for three D2C brands in Bengaluru." },
  { year: "2024", text: "Became a Meta Business Partner and launched the no-code flow builder." },
  { year: "2025", text: "Added the AI agent, Instagram automation and Razorpay payments." },
  { year: "2026", text: "Launched WhatsApp Business Calling and crossed 3,000 businesses." },
];

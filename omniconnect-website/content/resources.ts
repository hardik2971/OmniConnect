import type { LucideIcon } from "lucide-react";
import { ShoppingBag, CalendarCheck, PackageSearch, UserPlus, HelpCircle, Star, RefreshCcw, CreditCard, GraduationCap } from "lucide-react";

/* ---------- Use cases by industry ---------- */

/** Illustrative ways teams use OmniConnect. Generic: no named customers, quotes or invented results. */
export type IndustryUseCase = {
  industry: string;
  headline: string;
  summary: string;
  /** Product areas the play is built with. */
  builtWith: string[];
  /** Monogram tile colour. */
  color: string;
};

export const industryUseCases: IndustryUseCase[] = [
  {
    industry: "E-commerce & D2C",
    headline: "Confirm COD orders and offer a pay-now option",
    summary: "A confirmation flow asks customers to confirm each cash-on-delivery order and offers a payment link or UPI QR code to pay upfront.",
    builtWith: ["Automation", "Commerce and payments", "Shopify"],
    color: "#0b8a68",
  },
  {
    industry: "Real estate",
    headline: "Reply to every property enquiry straight away",
    summary: "An instant qualifying flow shares brochures, asks budget and timeline, and assigns interested buyers to the right agent.",
    builtWith: ["No-code chatbots", "Team inbox"],
    color: "#6d4aff",
  },
  {
    industry: "Healthcare retail",
    headline: "Let an AI agent take routine product and policy questions",
    summary: "An AI agent answers from your own product and policy content and hands anything complex to the team, with notes and history attached.",
    builtWith: ["AI agent", "Team inbox"],
    color: "#0c5246",
  },
  {
    industry: "Education",
    headline: "Qualify course enquiries around the clock",
    summary: "A course-finder bot asks a few questions after hours, and follow-up sequences keep applicants engaged until a counsellor picks up.",
    builtWith: ["No-code chatbots", "Follow-up sequences"],
    color: "#2fc596",
  },
  {
    industry: "Food & retail",
    headline: "Announce launches to the right segments",
    summary: "Segmented broadcasts with approved templates carry product drops and festive offers, and replies land in the shared inbox.",
    builtWith: ["Campaigns", "Contacts and segments"],
    color: "#5534f0",
  },
  {
    industry: "Hospitality",
    headline: "Run a concierge desk from one inbox",
    summary: "Guest requests, from cabs to late check-out, are assigned to the right desk, with canned responses for the questions that come up every day.",
    builtWith: ["Team inbox", "Canned responses"],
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
  { name: "Appointment requests", category: "Support", description: "Collect a preferred date and time in a WhatsApp Flows form and route the request to your team.", blocks: 11, icon: CalendarCheck },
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
  { title: "Conversational Commerce in India", description: "Cart recovery, COD conversion and in-chat payments, with practical playbooks for each.", pages: 36, topic: "Commerce", color: "#6d4aff" },
  { title: "Designing Chatbots People Like", description: "Flow patterns, button copy and handoff rules that keep conversations moving.", pages: 28, topic: "Automation", color: "#0c5246" },
  { title: "Support Teams on WhatsApp", description: "Response-time targets, staffing models and AI deflection for growing support teams.", pages: 31, topic: "Support", color: "#2fc596" },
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

/** What the platform is built around, in the order a customer conversation uses it. */
export const productPillars = [
  { label: "Inbox", text: "One shared WhatsApp inbox and calling for the whole team, with assignment, notes and the 24-hour window handled for you." },
  { label: "Engage", text: "Approved templates, broadcast campaigns, drips and sequences sent to the segments you choose." },
  { label: "Automate", text: "A no-code chatbot builder, automation rules, WhatsApp Flows and an AI agent that answers from your own knowledge base." },
  { label: "Sell", text: "Catalog, orders, checkout and payment links with Razorpay or Creem, plus Shopify and HubSpot connectors." },
];

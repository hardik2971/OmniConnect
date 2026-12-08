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
  LayoutGrid,
  Library,
  LineChart,
  Headphones,
  Briefcase,
  ShoppingBag,
  GraduationCap,
  HeartPulse,
  Building2,
  Landmark,
  Plane,
  Users,
  BookOpen,
  BookText,
  Calculator,
} from "lucide-react";

export type NavLink = { label: string; href: string; description?: string; icon?: LucideIcon };
export type NavColumn = { heading: string; links: NavLink[] };
export type NavItem = {
  label: string;
  href?: string;
  columns?: NavColumn[];
  /** Optional promo card shown at the end of the mega menu. */
  promo?: { title: string; body: string; href: string; cta: string };
};

export const navItems: NavItem[] = [
  {
    label: "Product",
    columns: [
      {
        heading: "Conversations",
        links: [
          { label: "Team Inbox", href: "/features/team-inbox", description: "Every chat, assigned and answered on time", icon: Inbox },
          { label: "WhatsApp Business Calling", href: "/features/whatsapp-business-calling", description: "Voice calls inside the same thread", icon: PhoneCall },
          { label: "Instagram Automation", href: "/features/instagram-automation", description: "Turn comments and DMs into leads", icon: Camera },
        ],
      },
      {
        heading: "Growth & automation",
        links: [
          { label: "Campaigns", href: "/features/campaigns", description: "Personalised broadcasts that get read", icon: Send },
          { label: "No-code Chatbots", href: "/features/no-code-chatbots", description: "Drag-and-drop flows with AI replies", icon: Workflow },
          { label: "WhatsApp Chatbot", href: "/features/whatsapp-chatbot", description: "An AI agent trained on your business", icon: Bot },
          { label: "Click-to-WhatsApp Ads", href: "/features/click-to-whatsapp-ads", description: "Ad clicks that open a conversation", icon: MousePointerClick },
        ],
      },
      {
        heading: "Platform",
        links: [
          { label: "WhatsApp Business API", href: "/features/whatsapp-business-api", description: "Official API access, green-tick support", icon: Code2 },
          { label: "Integrations overview", href: "/integrations/overview", description: "How OmniConnect fits your stack", icon: LayoutGrid },
          { label: "Integration library", href: "/integrations/library", description: "Shopify, HubSpot, Sheets, Razorpay and more", icon: Library },
        ],
      },
    ],
    promo: {
      title: "See every feature",
      body: "A tour of the whole platform, from first message to paid order.",
      href: "/features",
      cta: "Explore features",
    },
  },
  {
    label: "Solutions",
    columns: [
      {
        heading: "By team",
        links: [
          { label: "Marketing", href: "/solutions/marketing", description: "Acquire, nurture and re-engage", icon: LineChart },
          { label: "Sales", href: "/solutions/sales", description: "Qualify fast, follow up, close", icon: Briefcase },
          { label: "Support", href: "/solutions/support", description: "Resolve more with less waiting", icon: Headphones },
        ],
      },
      {
        heading: "By industry",
        links: [
          { label: "E-commerce & D2C", href: "/solutions/ecommerce", icon: ShoppingBag },
          { label: "Education", href: "/solutions/education", icon: GraduationCap },
          { label: "Healthcare", href: "/solutions/healthcare", icon: HeartPulse },
          { label: "Real estate", href: "/solutions/real-estate", icon: Building2 },
          { label: "Financial services", href: "/solutions/financial-services", icon: Landmark },
          { label: "Travel & hospitality", href: "/solutions/travel", icon: Plane },
        ],
      },
    ],
    promo: {
      title: "Estimate your return",
      body: "Plug in your numbers and see what WhatsApp automation is worth to you.",
      href: "/roi-calculator",
      cta: "Open ROI calculator",
    },
  },
  { label: "Pricing", href: "/pricing" },
  { label: "Integrations", href: "/integrations" },
  {
    label: "Resources",
    columns: [
      {
        heading: "Learn",
        links: [
          { label: "Blog", href: "/resources/blog", description: "Playbooks for WhatsApp growth", icon: BookOpen },
          { label: "Customer stories", href: "/resources/customers", description: "How teams use OmniConnect", icon: Users },
          { label: "Chatbot library", href: "/resources/chatbot-library", description: "Templates you can launch today", icon: Library },
          { label: "Ebooks", href: "/resources/ebooks", description: "Free in-depth guides", icon: BookText },
          { label: "ROI calculator", href: "/roi-calculator", description: "Model your WhatsApp payback", icon: Calculator },
        ],
      },
    ],
  },
];

export const companyLinks: NavLink[] = [
  { label: "About", href: "/about" },
  { label: "Careers", href: "/careers" },
  { label: "Contact sales", href: "/contact-sales" },
];

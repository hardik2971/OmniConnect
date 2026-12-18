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
  MessagesSquare,
  Voicemail,
  Sparkles,
  MessageSquareShare,
  Mail,
  Target,
  Kanban,
  CalendarDays,
  BarChart3,
  Lock,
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
        heading: "Talk to customers",
        links: [
          { label: "Omnichannel Inbox", href: "/features/omnichannel-inbox", description: "WhatsApp, Instagram, SMS, email and more", icon: MessagesSquare },
          { label: "Team Inbox", href: "/features/team-inbox", description: "Assign, note, tag and reply together", icon: Inbox },
          { label: "WhatsApp Calling", href: "/features/whatsapp-business-calling", description: "Voice calls inside the chat", icon: PhoneCall },
          { label: "Phone & Voice", href: "/features/phone-voice", description: "IVR, voice bots, Twilio and Exotel", icon: Voicemail },
        ],
      },
      {
        heading: "AI and automation",
        links: [
          { label: "AI Agent", href: "/features/whatsapp-chatbot", description: "Answers from your own content", icon: Bot },
          { label: "AI Copilot", href: "/features/ai-copilot", description: "Ask, then confirm the change", icon: Sparkles },
          { label: "No-code Chatbots", href: "/features/no-code-chatbots", description: "Chat and phone flows on a canvas", icon: Workflow },
          { label: "Automation", href: "/features/automation", description: "Rules, drips and sequences", icon: Zap },
          { label: "Comment to DM", href: "/features/comment-to-dm", description: "Instagram and Facebook comments", icon: MessageSquareShare },
        ],
      },
      {
        heading: "Grow and sell",
        links: [
          { label: "Campaigns", href: "/features/campaigns", description: "Any channel, with fallbacks", icon: Send },
          { label: "Email Marketing", href: "/features/email-marketing", description: "Templates and email campaigns", icon: Mail },
          { label: "Ads & Leads", href: "/features/ads-lead-generation", description: "Meta ads that start chats", icon: Target },
          { label: "Commerce & Payments", href: "/features/commerce-payments", description: "Shopify, WooCommerce, payments", icon: CreditCard },
        ],
      },
      {
        heading: "Run the business",
        links: [
          { label: "CRM & Pipeline", href: "/features/crm-pipeline", description: "Deals, HubSpot, Salesforce, Zoho", icon: Kanban },
          { label: "Bookings & Calendar", href: "/features/bookings-calendar", description: "Booking links, Google Calendar", icon: CalendarDays },
          { label: "Analytics", href: "/features/analytics", description: "Team, campaign and call reports", icon: BarChart3 },
          { label: "Security & Roles", href: "/features/security-roles", description: "Roles, 2-step sign-in, masking", icon: Lock },
          { label: "WhatsApp Business API", href: "/features/whatsapp-business-api", description: "Official access, REST API", icon: Code2 },
        ],
      },
    ],
    promo: {
      title: "See every feature",
      body: "A tour of the whole platform, from first message to paid order.",
      href: "/features",
      cta: "Explore all features",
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
      body: "Plug in your numbers and see what faster replies and automation are worth to you.",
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
          { label: "Blog", href: "/resources/blog", description: "Playbooks for conversational growth", icon: BookOpen },
          { label: "Use cases", href: "/resources/customers", description: "How teams use OmniConnect", icon: Users },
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
  { label: "Contact sales", href: "/contact-sales" },
];

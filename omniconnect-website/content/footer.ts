export type FooterColumn = { heading: string; links: { label: string; href: string }[] };

export const footerColumns: FooterColumn[] = [
  {
    heading: "Product",
    links: [
      { label: "All features", href: "/features" },
      { label: "Omnichannel Inbox", href: "/features/omnichannel-inbox" },
      { label: "Team Inbox", href: "/features/team-inbox" },
      { label: "WhatsApp Calling", href: "/features/whatsapp-business-calling" },
      { label: "Phone & Voice", href: "/features/phone-voice" },
      { label: "AI Agent", href: "/features/whatsapp-chatbot" },
      { label: "AI Copilot", href: "/features/ai-copilot" },
      { label: "No-code Chatbots", href: "/features/no-code-chatbots" },
      { label: "Automation", href: "/features/automation" },
      { label: "Comment to DM", href: "/features/comment-to-dm" },
    ],
  },
  {
    heading: "Grow and run",
    links: [
      { label: "Campaigns", href: "/features/campaigns" },
      { label: "Email Marketing", href: "/features/email-marketing" },
      { label: "Ads & Leads", href: "/features/ads-lead-generation" },
      { label: "Commerce & Payments", href: "/features/commerce-payments" },
      { label: "CRM & Pipeline", href: "/features/crm-pipeline" },
      { label: "Bookings & Calendar", href: "/features/bookings-calendar" },
      { label: "Analytics", href: "/features/analytics" },
      { label: "Security & Roles", href: "/features/security-roles" },
      { label: "WhatsApp Business API", href: "/features/whatsapp-business-api" },
      { label: "Pricing", href: "/pricing" },
    ],
  },
  {
    heading: "Solutions",
    links: [
      { label: "Marketing", href: "/solutions/marketing" },
      { label: "Sales", href: "/solutions/sales" },
      { label: "Support", href: "/solutions/support" },
      { label: "E-commerce & D2C", href: "/solutions/ecommerce" },
      { label: "Education", href: "/solutions/education" },
      { label: "Healthcare", href: "/solutions/healthcare" },
      { label: "Real estate", href: "/solutions/real-estate" },
    ],
  },
  {
    heading: "Resources",
    links: [
      { label: "Blog", href: "/resources/blog" },
      { label: "Use cases", href: "/resources/customers" },
      { label: "Chatbot library", href: "/resources/chatbot-library" },
      { label: "Ebooks", href: "/resources/ebooks" },
      { label: "Integrations", href: "/integrations" },
      { label: "ROI calculator", href: "/roi-calculator" },
    ],
  },
  {
    heading: "Company",
    links: [
      { label: "About", href: "/about" },
      { label: "Contact sales", href: "/contact-sales" },
      { label: "Book a demo", href: "/book-a-demo" },
    ],
  },
];

export const legalLinks = [
  { label: "Privacy", href: "/legal/privacy" },
  { label: "Terms", href: "/legal/terms" },
  { label: "Refunds", href: "/legal/refund" },
  { label: "Cookies", href: "/legal/cookies" },
];

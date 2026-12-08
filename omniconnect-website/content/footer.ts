export type FooterColumn = { heading: string; links: { label: string; href: string }[] };

export const footerColumns: FooterColumn[] = [
  {
    heading: "Product",
    links: [
      { label: "All features", href: "/features" },
      { label: "Team Inbox", href: "/features/team-inbox" },
      { label: "Campaigns", href: "/features/campaigns" },
      { label: "No-code Chatbots", href: "/features/no-code-chatbots" },
      { label: "WhatsApp Chatbot", href: "/features/whatsapp-chatbot" },
      { label: "WhatsApp Calling", href: "/features/whatsapp-business-calling" },
      { label: "Click-to-WhatsApp Ads", href: "/features/click-to-whatsapp-ads" },
      { label: "Instagram Automation", href: "/features/instagram-automation" },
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
      { label: "Customer stories", href: "/resources/customers" },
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
      { label: "Careers", href: "/careers" },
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

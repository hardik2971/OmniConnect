/**
 * Legal documents. This is template text for launch preparation and must be
 * reviewed by counsel before the site goes live.
 */
export type LegalSection = { heading: string; paragraphs: string[]; list?: string[] };
export type LegalDoc = { slug: string; title: string; summary: string; sections: LegalSection[] };

export const legalDocs: LegalDoc[] = [
  {
    slug: "privacy",
    title: "Privacy Policy",
    summary: "What personal data OmniConnect collects, why, and the choices you have.",
    sections: [
      {
        heading: "Who we are",
        paragraphs: [
          "OmniConnect Technologies Pvt. Ltd. (\"OmniConnect\", \"we\") provides a WhatsApp Business messaging platform. This policy covers our website and the personal data we process as a data controller. When our customers use OmniConnect to message their own customers, they are the controller and we act as their processor.",
        ],
      },
      {
        heading: "Data we collect",
        paragraphs: ["We collect only what we need to run the service and talk to you about it:"],
        list: [
          "Contact details you give us in forms, such as name, work email, phone and company.",
          "Account data, such as login details, workspace settings and billing information.",
          "Usage data, such as pages visited, device type and approximate location, collected with your consent where required.",
          "Message content and metadata processed on behalf of our customers to deliver the service.",
        ],
      },
      {
        heading: "How we use it",
        paragraphs: [
          "We use personal data to provide and secure the service, respond to enquiries, process payments, improve the product and, with your permission, send product updates. We do not sell personal data, and we never use customers' message content to train shared AI models.",
        ],
      },
      {
        heading: "Sharing",
        paragraphs: [
          "We share data with sub-processors that help us run the service, such as Meta (for WhatsApp delivery), cloud hosting and payment providers, under written agreements. We disclose data to authorities only where the law requires it.",
        ],
      },
      {
        heading: "Retention and security",
        paragraphs: [
          "We keep data only as long as needed for the purposes above or as required by law. Data is encrypted in transit and at rest, access is role-based and logged, and we review our controls regularly.",
        ],
      },
      {
        heading: "Your rights",
        paragraphs: [
          "Under the Digital Personal Data Protection Act, 2023 and other applicable laws you may request access, correction or erasure of your personal data, withdraw consent, and nominate someone to act for you. Write to privacy@omniconnect.example and we will respond within 30 days.",
        ],
      },
    ],
  },
  {
    slug: "terms",
    title: "Terms of Service",
    summary: "The agreement between you and OmniConnect when you use our platform.",
    sections: [
      {
        heading: "Accepting these terms",
        paragraphs: ["By creating an account or using OmniConnect you agree to these terms on behalf of yourself or the organisation you represent."],
      },
      {
        heading: "Your account",
        paragraphs: ["You are responsible for activity in your workspace, for keeping credentials secure and for the accuracy of the information you provide."],
      },
      {
        heading: "Acceptable use",
        paragraphs: ["You must comply with WhatsApp's Business and Commerce policies and applicable law. In particular you must not:"],
        list: [
          "Message people who have not opted in to receive messages from you.",
          "Send spam, misleading content or prohibited goods and services.",
          "Attempt to disrupt, reverse-engineer or overload the service.",
        ],
      },
      {
        heading: "Fees",
        paragraphs: [
          "Subscription fees are billed in advance for the chosen cycle. Meta's messaging charges are billed by Meta to your WhatsApp Business Account and are not part of your subscription. Taxes are added where applicable.",
        ],
      },
      {
        heading: "Availability and changes",
        paragraphs: ["We work to keep OmniConnect available and may update features over time. Material changes to these terms will be notified at least 30 days in advance."],
      },
      {
        heading: "Liability",
        paragraphs: [
          "To the extent permitted by law, our total liability is limited to the fees you paid in the twelve months before the claim. We are not liable for indirect or consequential losses, or for outages of Meta's platform.",
        ],
      },
      {
        heading: "Governing law",
        paragraphs: ["These terms are governed by the laws of India, and the courts of Bengaluru have exclusive jurisdiction."],
      },
    ],
  },
  {
    slug: "refund",
    title: "Refund Policy",
    summary: "When subscription fees can be refunded.",
    sections: [
      {
        heading: "Free trial",
        paragraphs: ["Every workspace starts with a 14-day free trial, with no card required, so you can evaluate OmniConnect before paying anything."],
      },
      {
        heading: "Subscriptions",
        paragraphs: [
          "Monthly subscriptions can be cancelled at any time and remain active until the end of the paid period; they are not refunded pro rata. Yearly subscriptions cancelled within 14 days of the first payment are refunded in full.",
        ],
      },
      {
        heading: "Meta messaging charges",
        paragraphs: ["Meta bills messaging charges directly to your WhatsApp Business Account. OmniConnect does not collect them, so refunds for them are handled by Meta."],
      },
      {
        heading: "How to request a refund",
        paragraphs: ["Email billing@omniconnect.example from your account's billing email. Approved refunds are processed to the original payment method within 7 to 10 working days."],
      },
    ],
  },
  {
    slug: "cookies",
    title: "Cookie Policy",
    summary: "How this website uses cookies and similar technologies.",
    sections: [
      {
        heading: "What cookies are",
        paragraphs: ["Cookies are small files stored by your browser. They help websites remember preferences and understand how pages are used."],
      },
      {
        heading: "Cookies we use",
        paragraphs: ["This website uses the following categories:"],
        list: [
          "Strictly necessary: required for security and basic functions, including remembering your cookie choice. Always on.",
          "Analytics: Google Analytics and Microsoft Clarity, where enabled, help us understand which pages are useful. Only loaded after you accept analytics.",
        ],
      },
      {
        heading: "Managing cookies",
        paragraphs: ["You can change your choices at any time from the cookie preferences link in the footer, or block cookies in your browser settings. Blocking necessary cookies may affect how the site works."],
      },
    ],
  },
];

export const getLegalDoc = (slug: string) => legalDocs.find((d) => d.slug === slug);
export const legalSlugs = legalDocs.map((d) => d.slug);

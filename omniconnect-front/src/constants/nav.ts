import {
  BarChart3, Bell, BookOpen, Bot, Cable, CalendarDays, CreditCard, HelpCircle, LayoutDashboard, Megaphone,
  Headset, Kanban, MessagesSquare, Phone, Settings, ShoppingBag, Users, UsersRound, Workflow,
  type LucideIcon,
} from "lucide-react"
import type { AppModule } from "@/lib/rbac"

export interface NavChild {
  label: string
  href: string
  module?: AppModule
}

export interface NavItem {
  label: string
  href: string
  icon: LucideIcon
  module?: AppModule
  /** Any of these modules grants the item. */
  anyOf?: AppModule[]
  children?: NavChild[]
  badge?: "inbox" | "notifications"
  /** Shown only to the OmniConnect team members who answer support tickets. */
  supportOnly?: boolean
}

export interface NavGroup {
  label: string
  items: NavItem[]
}

export const NAV: NavGroup[] = [
  {
    label: "Conversations",
    items: [
      { label: "Dashboard", href: "/dashboard", icon: LayoutDashboard, module: "dashboard" },
      { label: "Team inbox", href: "/inbox", icon: MessagesSquare, module: "inbox", badge: "inbox" },
      { label: "Groups", href: "/groups", icon: UsersRound, module: "inbox" },
      {
        label: "Calls",
        href: "/calling",
        icon: Phone,
        anyOf: ["inbox", "automation", "campaigns"],
        children: [
          { label: "WhatsApp calls", href: "/calling", module: "inbox" },
          { label: "Phone calls", href: "/calling/phone", module: "inbox" },
          { label: "Voice bots", href: "/calling/voice-bots", module: "automation" },
          { label: "Voice campaigns", href: "/calling/voice-campaigns", module: "campaigns" },
          { label: "Phone numbers", href: "/calling/numbers", module: "settings" },
        ],
      },
      { label: "Notifications", href: "/notifications", icon: Bell, module: "inbox", badge: "notifications" },
    ],
  },
  {
    label: "Engage",
    items: [
      {
        label: "Contacts",
        href: "/contacts",
        icon: Users,
        module: "contacts",
        children: [
          { label: "All contacts", href: "/contacts" },
          { label: "Ad leads", href: "/contacts/leads" },
          { label: "Segments", href: "/contacts/segments" },
          { label: "Attributes", href: "/contacts/attributes" },
          { label: "Import", href: "/contacts/import" },
        ],
      },
      { label: "Pipelines", href: "/pipelines", icon: Kanban, module: "crm" },
      {
        label: "Calendar",
        href: "/calendar",
        icon: CalendarDays,
        module: "crm",
        children: [
          { label: "Appointments", href: "/calendar" },
          { label: "Booking links", href: "/calendar/links" },
          { label: "Staff", href: "/calendar/staff" },
        ],
      },
      {
        label: "Campaigns",
        href: "/campaigns",
        icon: Megaphone,
        anyOf: ["campaigns", "templates"],
        children: [
          { label: "All campaigns", href: "/campaigns", module: "campaigns" },
          { label: "Scheduled", href: "/campaigns/scheduled", module: "campaigns" },
          { label: "Meta ads", href: "/campaigns/ads", module: "campaigns" },
          { label: "Social posts", href: "/campaigns/social", module: "campaigns" },
          { label: "Template library", href: "/campaigns/templates", module: "templates" },
          { label: "Your templates", href: "/campaigns/templates/your", module: "templates" },
        ],
      },
      {
        label: "Automations",
        href: "/automations",
        icon: Workflow,
        module: "automation",
        children: [
          { label: "Rules", href: "/automations" },
          { label: "Chatbots", href: "/automations/chatbots" },
          { label: "AI agents", href: "/automations/ai-agents" },
          { label: "Comment to DM", href: "/automations/comments" },
          { label: "Drips", href: "/automations/drips" },
          { label: "Sequences", href: "/automations/sequences" },
          { label: "WhatsApp Flows", href: "/automations/whatsapp-flows" },
        ],
      },
      { label: "Knowledge base", href: "/knowledge-base", icon: BookOpen, module: "automation" },
    ],
  },
  {
    label: "Grow",
    items: [
      {
        label: "Commerce",
        href: "/commerce/catalog",
        icon: ShoppingBag,
        module: "commerce",
        children: [
          { label: "Catalog", href: "/commerce/catalog" },
          { label: "All orders", href: "/commerce/all-orders" },
          { label: "Orders", href: "/commerce/orders" },
          { label: "Order automations", href: "/commerce/order-automations" },
          { label: "Checkout", href: "/commerce/checkout" },
          { label: "Payments", href: "/commerce/payments" },
          { label: "Discounts", href: "/commerce/discounts" },
          { label: "WooCommerce", href: "/commerce/woocommerce" },
          { label: "Shopify store", href: "/commerce/shopify" },
          { label: "Shopify orders", href: "/commerce/shopify-orders" },
          { label: "Abandoned carts", href: "/commerce/abandoned-carts" },
          { label: "Storefront", href: "/commerce/storefront" },
        ],
      },
      {
        label: "Connectors",
        href: "/connectors/api",
        icon: Cable,
        module: "connectors",
        children: [
          { label: "API access", href: "/connectors/api" },
          { label: "Webhooks", href: "/connectors/webhooks" },
          { label: "API reference", href: "/connectors/reference" },
          { label: "Integrations", href: "/connectors/integrations" },
        ],
      },
      {
        label: "Analytics",
        href: "/analytics/inbox",
        icon: BarChart3,
        module: "analytics",
        children: [
          { label: "Inbox", href: "/analytics/inbox" },
          { label: "WhatsApp calls", href: "/analytics/whatsapp-calls" },
          { label: "Cart recovery", href: "/analytics/cart-recovery" },
        ],
      },
    ],
  },
  {
    label: "Account",
    items: [
      {
        label: "Billing",
        href: "/billing/your-plan",
        icon: CreditCard,
        module: "billing",
        children: [
          { label: "Your plan", href: "/billing/your-plan" },
          { label: "Switch plan", href: "/billing/switch-plan" },
          { label: "Billing details", href: "/billing/details" },
          { label: "Charges", href: "/billing/charges" },
        ],
      },
      { label: "Support desk", href: "/support-desk", icon: Headset, supportOnly: true },
      { label: "Settings", href: "/settings", icon: Settings },
      {
        label: "Help",
        href: "/help",
        icon: HelpCircle,
        children: [
          { label: "Guides", href: "/help" },
          { label: "Support tickets", href: "/help/tickets" },
        ],
      },
    ],
  },
]

export const AI_ICON = Bot

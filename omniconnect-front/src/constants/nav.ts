import {
  BarChart3, Bell, BookOpen, Bot, Cable, CreditCard, HelpCircle, LayoutDashboard, Megaphone,
  MessagesSquare, Phone, Settings, ShoppingBag, Users, UsersRound, Workflow,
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
      { label: "Calls", href: "/calling", icon: Phone, module: "inbox" },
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
          { label: "Segments", href: "/contacts/segments" },
          { label: "Attributes", href: "/contacts/attributes" },
          { label: "Import", href: "/contacts/import" },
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
          { label: "Orders", href: "/commerce/orders" },
          { label: "Order automations", href: "/commerce/order-automations" },
          { label: "Checkout", href: "/commerce/checkout" },
          { label: "Payments", href: "/commerce/payments" },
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
      { label: "Settings", href: "/settings", icon: Settings },
      { label: "Help", href: "/help", icon: HelpCircle },
    ],
  },
]

export const AI_ICON = Bot

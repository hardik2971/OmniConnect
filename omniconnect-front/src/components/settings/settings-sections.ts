import {
  Archive, Ban, Bell, BookMarked, Building2, CalendarClock, Clock, FileBarChart, Globe, Inbox, MessageSquareQuote, Shield,
  RadioTower, Smartphone, Sparkles, Tags, User, Users, UsersRound, Waypoints, type LucideIcon,
} from "lucide-react"
import type { AppModule } from "@/lib/rbac"

export interface SettingsSection {
  href: string
  label: string
  description: string
  icon: LucideIcon
  /** null = every member (their own account). */
  module: AppModule | null
  group: "Your account" | "Workspace" | "Inbox" | "Data"
}

export const SETTINGS_SECTIONS: SettingsSection[] = [
  { href: "/settings/profile", label: "Profile", description: "Your name, photo and password.", icon: User, module: null, group: "Your account" },
  { href: "/settings/security", label: "Security", description: "Two-step verification, and where you're signed in.", icon: Shield, module: null, group: "Your account" },
  { href: "/settings/notifications", label: "Notifications", description: "What you're alerted about, and where.", icon: Bell, module: null, group: "Your account" },
  { href: "/settings/workspace", label: "Workspace", description: "Business name, timezone and deal currency.", icon: Building2, module: "settings", group: "Workspace" },
  { href: "/settings/team", label: "Members", description: "Invite people and choose their roles.", icon: Users, module: "user_management", group: "Workspace" },
  { href: "/settings/teams", label: "Teams", description: "Group members to route conversations.", icon: UsersRound, module: "user_management", group: "Workspace" },
  { href: "/settings/channels", label: "Channels", description: "Telegram, SMS, Messenger, Instagram and the rest.", icon: RadioTower, module: "settings", group: "Workspace" },
  { href: "/settings/channel", label: "WhatsApp channel", description: "Connect your number and edit the business profile.", icon: Smartphone, module: "settings", group: "Workspace" },
  { href: "/settings/website-chat", label: "Website chat", description: "Add a chat button to your website.", icon: Globe, module: "settings", group: "Workspace" },
  { href: "/settings/business-hours", label: "Business hours", description: "When you're open, and the away message.", icon: Clock, module: "settings", group: "Workspace" },
  { href: "/settings/ai-providers", label: "AI providers", description: "Your own AI keys, models and token usage.", icon: Sparkles, module: "settings", group: "Workspace" },
  { href: "/settings/inbox", label: "Inbox & chatbot", description: "Assignment, auto-replies and bot behaviour.", icon: Inbox, module: "settings", group: "Inbox" },
  { href: "/settings/canned-responses", label: "Canned responses", description: "Saved replies agents insert with a shortcut.", icon: MessageSquareQuote, module: "settings", group: "Inbox" },
  { href: "/settings/tags", label: "Tags", description: "Labels for contacts and conversations.", icon: Tags, module: "settings", group: "Inbox" },
  { href: "/settings/materials", label: "Materials", description: "Reusable text, media and assignment presets.", icon: BookMarked, module: "settings", group: "Inbox" },
  { href: "/settings/contact-sources", label: "Contact sources", description: "Where your contacts came from.", icon: Waypoints, module: "settings", group: "Data" },
  { href: "/settings/blocked-contacts", label: "Blocked contacts", description: "Numbers that can't message you.", icon: Ban, module: "settings", group: "Data" },
  { href: "/settings/reports", label: "Scheduled reports", description: "Email account reports on a schedule.", icon: CalendarClock, module: "settings", group: "Data" },
  { href: "/settings/backups", label: "Backups", description: "Export or import workspace data and chats.", icon: Archive, module: "settings", group: "Data" },
]

export const REPORT_ICON = FileBarChart

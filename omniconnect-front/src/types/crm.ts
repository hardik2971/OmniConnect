import type { BusinessHoursDay } from "@/types/models"

/** Colour names the API stores for stages and staff; each maps to a `--tint-*` token. */
export const TINTS = ["green", "blue", "indigo", "purple", "pink", "amber", "teal", "cyan", "red", "slate"] as const
export type Tint = (typeof TINTS)[number]

export type DealStatus = "open" | "won" | "lost"
export type DealPriority = "low" | "medium" | "high"

export interface PipelineStage {
  id: string
  name: string
  color: Tint
  probability: number
  /** Days without activity before a deal is flagged; null = never. */
  rotting_days: number | null
  type: DealStatus
  position: number
}

export interface Pipeline {
  id: string
  name: string
  is_default: boolean
  deals_count: number
  stages: PipelineStage[]
}

export interface Deal {
  id: string
  pipeline_id: string
  stage_id: string
  stage_name: string | null
  stage_color: Tint | null
  title: string
  value: number
  priority: DealPriority
  status: DealStatus
  contact_id: string | null
  contact_name: string | null
  owner_id: string | null
  owner_name: string | null
  expected_close_date: string | null
  description: string | null
  is_rotting: boolean
  is_overdue: boolean
  stage_changed_at: string | null
  last_activity_at: string | null
  closed_at: string | null
  created_at: string
}

export interface DealBody {
  title: string
  stage_id: string
  value?: number
  priority?: DealPriority
  contact_id?: string | null
  owner_id?: string | null
  expected_close_date?: string | null
  description?: string | null
}

export interface BoardStage extends PipelineStage {
  deals_count: number
  total_value: number
  /** The first 100 deals of the column. */
  deals: Deal[]
}

export interface PipelineBoard {
  currency: string
  stages: BoardStage[]
}

export interface PipelineStats {
  currency: string
  open_count: number
  open_value: number
  weighted_forecast: number
  won_count: number
  won_value: number
  lost_count: number
  win_rate: number | null
  average_open_value: number
}

export interface StaffMember {
  id: string
  name: string
  user_id: string | null
  user_name: string | null
  designation: string | null
  email: string | null
  phone: string | null
  color: Tint
  is_active: boolean
  timezone: string | null
  working_hours: BusinessHoursDay[]
  /** Their own Google calendar (reached through the workspace's Google connection); null: the workspace calendar. */
  google_calendar_id: string | null
  /** The connected Google account's access found by the last check: owner | writer | reader | freeBusyReader | none. */
  google_calendar_access: string | null
  google_calendar_checked_at: string | null
  days_per_week: number
  created_at: string
}

/** POST /staff/{id}/google-calendar/verify */
export interface CalendarCheck {
  calendar_id: string
  name: string | null
  access_role: string
  writable: boolean
  /** The connected Google account. */
  account: string | null
}

export interface SchedulingLink {
  id: string
  name: string
  slug: string
  /** Public booking page. */
  url: string
  description: string | null
  duration_minutes: number
  buffer_minutes: number
  min_notice_minutes: number
  max_days_ahead: number
  is_active: boolean
  staff: { id: string; name: string; color: Tint; is_active: boolean }[]
  appointments_count: number
  created_at: string
}

export type AppointmentStatus = "scheduled" | "completed" | "cancelled" | "no_show"

export interface Appointment {
  id: string
  contact_id: string
  contact_name: string | null
  contact_phone: string | null
  staff_member_id: string | null
  staff_name: string | null
  staff_color: Tint | null
  scheduling_link_id: string | null
  service_name: string | null
  starts_at: string
  ends_at: string
  timezone: string
  status: AppointmentStatus
  source: "manual" | "link"
  notes: string | null
  created_at: string
}

export interface BookingPage {
  name: string
  description: string | null
  duration_minutes: number
  max_days_ahead: number
  business_name: string
  logo_url: string | null
  timezone: string
}

export interface BookingBody {
  starts_at: string
  name: string
  country_code: string
  phone: string
  email?: string | null
  notes?: string | null
}

export type ActivityType = "note" | "deal" | "appointment" | "campaign" | "order" | "chat"

export interface ActivityItem {
  id: string
  type: ActivityType
  at: string
  title: string
  detail: string | null
  by: string | null
}

export type TicketStatus = "open" | "pending" | "resolved" | "closed"
export type TicketCategory = "general" | "billing" | "technical" | "feature_request" | "account"

export interface TicketMessage {
  id: string
  author_type: "customer" | "agent"
  author_name: string | null
  body: string
  attachment: { name: string; mime: string | null; size: number | null } | null
  created_at: string
}

export interface SupportTicket {
  id: string
  number: number
  subject: string
  category: TicketCategory
  priority: DealPriority
  status: TicketStatus
  requested_by: string | null
  last_reply_at: string | null
  created_at: string
  messages?: TicketMessage[]
}

/** A ticket as the OmniConnect team sees it. */
export interface DeskTicket extends SupportTicket {
  requester_email: string | null
  workspace: { name: string | null; code: string | null }
}

/* Domain models as returned by the OmniConnect API (snake_case, UUID ids).
   Fields the UI does not strictly need are optional so the UI degrades
   gracefully while the Laravel API is built in parallel. */

export type Role =
  | "owner"
  | "administrator"
  | "broadcast_manager"
  | "template_manager"
  | "contact_manager"
  | "operator"
  | "developer"
  | "dashboard_viewer"
  | "billing_manager"
  | "automation_manager"

export interface User {
  id: string
  name: string
  email: string
  phone?: string | null
  avatar_url?: string | null
  profile_picture?: string | null
  roles?: Role[]
  status?: string
  two_factor_enabled?: boolean
  last_login_at?: string | null
  created_at?: string
}

export interface Business {
  id: string
  name: string
  logo_url?: string | null
  timezone?: string | null
  currency?: string | null
  onboarding_completed?: boolean
  whatsapp_connected?: boolean
  roles?: Role[]
}

export interface AuthPayload {
  token?: string
  user: User
  business?: Business | null
  roles?: Role[]
  /** Set when the login needs a second factor before a token is issued. */
  requires_2fa?: boolean
  two_factor_method?: "email" | "totp"
  challenge_token?: string
  /** Set when the user belongs to several businesses and must pick one. */
  requires_account_selection?: boolean
  accounts?: (Business & { roles?: Role[] })[]
}

export interface Me {
  user: User
  business: Business | null
  roles: Role[]
}

// ─── Contacts ────────────────────────────────────────────────────────────────
export interface ContactAttribute {
  key: string
  value: string
}
export interface Contact {
  id: string
  name: string
  country_code?: string
  contact_no?: string
  phone?: string
  wa_id?: string
  email?: string | null
  source?: string | null
  allow_campaign?: boolean
  is_blocked?: boolean
  tags?: string[]
  attributes?: ContactAttribute[] | Record<string, string>
  last_message_at?: string | null
  created_at: string
  updated_at?: string
}

export interface Segment {
  id: string
  name: string
  description?: string | null
  rules?: unknown
  contacts_count?: number
  created_at: string
}

export interface AttributeKey {
  id: string
  name: string
  type?: "text" | "number" | "date" | "dropdown" | "boolean" | string
  options?: string[]
  created_at?: string
}

export interface Tag {
  id: string
  name: string
  color?: string | null
  usage_count?: number
  created_at?: string
}

// ─── Inbox ───────────────────────────────────────────────────────────────────
export type ConversationStatus = "open" | "pending" | "solved" | "blocked"
export type MessageDirection = "in" | "out"
export type MessageType =
  | "text" | "image" | "video" | "audio" | "document" | "sticker"
  | "location" | "contact" | "template" | "interactive" | "system" | "reaction"
export type MessageStatus = "queued" | "sent" | "delivered" | "read" | "failed"

export interface ConversationContact {
  id: string
  name: string
  country_code?: string
  contact_no?: string
  phone?: string
  source?: string | null
  allow_campaign?: boolean
}

export interface Conversation {
  id: string
  contact_id: string
  contact: ConversationContact | null
  channel?: "whatsapp" | "instagram"
  status: ConversationStatus
  folder?: "unassigned" | "assigned" | "all"
  assignee_id: string | null
  assignee_name?: string | null
  team_id?: string | null
  teams?: { id: string; name: string }[]
  is_bot_active?: boolean
  ai_agent_active?: boolean
  is_favorite?: boolean
  is_pinned?: boolean
  is_expired?: boolean
  window_state?: "open" | "expired" | "awaiting_reply"
  last_inbound_at?: string | null
  unread_count: number
  last_message: {
    id: string
    text: string | null
    type: MessageType
    direction: MessageDirection
    created_at: string
    status: MessageStatus | null
  } | null
  tags: string[]
  created_at: string
  updated_at: string
}

export interface InboxSummary {
  all?: number
  unassigned?: number
  assigned?: number
  mine?: number
  open?: number
  pending?: number
  solved?: number
  unread?: number
  [key: string]: number | undefined
}

export interface MessageMedia {
  url: string
  mime_type?: string
  file_name?: string | null
  size_bytes?: number | null
  caption?: string | null
}

export interface Message {
  id: string
  conversation_id: string
  direction: MessageDirection
  type: MessageType
  text: string | null
  media?: MessageMedia | null
  template?: { name: string; language?: string; body?: string; variables?: Record<string, string> } | null
  interactive?: { buttons?: string[]; variant?: string } | null
  location?: { latitude: number; longitude: number; name?: string | null; address?: string | null } | null
  reactions?: Record<string, string> | null
  reply_to_id?: string | null
  reply_to?: { id: string; text: string | null; type: MessageType } | null
  sender?: { id: string; name: string; type: "agent" | "bot" | "customer" }
  status: MessageStatus | null
  error?: { code: string; message: string } | null
  pin?: { pinned_at: string; expires_at: string } | null
  created_at: string
  client_message_id?: string
}

export interface ConversationNote {
  id: string
  conversation_id: string
  body: string
  author?: { id: string; name: string } | null
  created_at: string
}

export interface CannedResponse {
  id: string
  title: string
  shortcut?: string | null
  body: string
  created_at?: string
}

// ─── Campaigns & templates ────────────────────────────────────────────────────
export type CampaignStatus = "draft" | "scheduled" | "running" | "processing" | "completed" | "failed" | "paused" | "cancelled"

export interface Campaign {
  id: string
  name: string | null
  channel?: string
  campaign_type?: "one_time" | "drip" | string
  audience_type?: "segment" | "contacts" | "all" | "csv" | string
  segment_id?: string | null
  segment?: { id: string; name: string } | null
  contact_ids?: string[]
  message_template_id?: string | null
  message_template?: { id: string; name: string; language: string; status?: string } | null
  template_language?: string | null
  template_variables?: Record<string, unknown> | null
  schedule_type?: "now" | "later" | string
  scheduled_at?: string | null
  timezone?: string | null
  status: CampaignStatus
  started_at?: string | null
  completed_at?: string | null
  total_recipients?: number
  sent_count?: number
  delivered_count?: number
  read_count?: number
  replied_count?: number
  failed_count?: number
  skipped_count?: number
  created_at: string
}

export interface CampaignRecipient {
  id: string
  contact_id: string
  contact_name?: string
  phone?: string
  status: string
  error?: string | null
  sent_at?: string | null
  delivered_at?: string | null
  read_at?: string | null
}

export interface CampaignStats {
  total_campaigns?: number
  messages_sent?: number
  delivered?: number
  read?: number
  replied?: number
  failed?: number
  delivery_rate?: number
  read_rate?: number
  [key: string]: number | undefined
}

export interface CampaignLimits {
  tier?: string
  daily_limit?: number
  used_today?: number
  remaining?: number
  quality_rating?: string
}

export type TemplateCategory = "MARKETING" | "UTILITY" | "AUTHENTICATION"
export type TemplateButton =
  | { type: "QUICK_REPLY"; text: string }
  | { type: "URL"; text: string; url: string }
  | { type: "PHONE_NUMBER"; text: string; phone_number: string }
  | { type: "COPY_CODE"; text?: string; example?: string }

export interface TemplateComponent {
  type: "HEADER" | "BODY" | "FOOTER" | "BUTTONS"
  format?: "TEXT" | "IMAGE" | "VIDEO" | "DOCUMENT" | "LOCATION"
  text?: string
  buttons?: TemplateButton[]
  example?: unknown
}

export interface MessageTemplate {
  id: string
  name: string
  language: string
  category: TemplateCategory | string
  status: "APPROVED" | "PENDING" | "REJECTED" | "PAUSED" | "DISABLED" | string
  components: TemplateComponent[]
  rejected_reason?: string | null
  meta_template_id?: string | null
  quality_score?: string | null
  created_at: string
}

export interface CatalogTemplate {
  id: string
  name: string
  industry?: string
  category?: string
  language?: string
  description?: string
  components: TemplateComponent[]
}

// ─── Automation ───────────────────────────────────────────────────────────────
export interface Rule {
  id: string
  name: string
  trigger: string | { type: string; [k: string]: unknown }
  conditions?: unknown[]
  actions?: unknown[]
  is_active: boolean
  run_count?: number
  last_run_at?: string | null
  created_at: string
}

export interface DripStep {
  id?: string
  delay_value: number
  delay_unit: "minutes" | "hours" | "days"
  message_template_id?: string | null
  template_name?: string | null
  message?: string | null
}

export interface Drip {
  id: string
  name: string
  description?: string | null
  status?: string
  is_active?: boolean
  steps?: DripStep[]
  enrolled_count?: number
  created_at: string
}

export interface BotFlow {
  id: string
  name: string
  description?: string | null
  is_active?: boolean
  status?: string
  trigger_type?: string
  keywords?: string[]
  nodes?: BotNode[]
  edges?: BotEdge[]
  runs_count?: number
  updated_at?: string
  created_at: string
}

export interface BotNode {
  id: string
  type: string
  position: { x: number; y: number }
  data: Record<string, unknown>
}

export interface BotEdge {
  id: string
  source: string
  target: string
  sourceHandle?: string | null
  targetHandle?: string | null
}

export interface WhatsAppFlow {
  id: string
  name: string
  status: "DRAFT" | "PUBLISHED" | "DEPRECATED" | string
  categories?: string[]
  meta_flow_id?: string | null
  json?: unknown
  preview_url?: string | null
  created_at: string
}

// ─── Commerce ────────────────────────────────────────────────────────────────
export interface Product {
  id: string
  name: string
  description?: string | null
  price: number
  sale_price?: number | null
  currency?: string
  image_url?: string | null
  sku?: string | null
  stock?: number | null
  is_active?: boolean
  retailer_id?: string | null
  created_at: string
}

export interface OrderItem {
  name: string
  quantity: number
  price: number
}
export interface Order {
  id: string
  order_number?: string
  contact?: { id: string; name: string; phone?: string } | null
  items?: OrderItem[]
  total: number
  currency?: string
  status: string
  payment_status?: string
  payment_method?: string | null
  source?: string
  created_at: string
}

export interface PaymentRequest {
  id: string
  amount: number
  currency?: string
  description?: string | null
  status: string
  short_url?: string | null
  contact?: { id: string; name: string } | null
  reference_id?: string | null
  expires_at?: string | null
  created_at: string
}

export interface PaymentTransaction {
  id: string
  amount: number
  currency?: string
  status: string
  method?: string | null
  payment_id?: string | null
  contact?: { id: string; name: string } | null
  created_at: string
}

// ─── Connectors ──────────────────────────────────────────────────────────────
export interface ApiToken {
  id: string
  name: string
  prefix?: string
  scopes: string[]
  last_used_at?: string | null
  expires_at?: string | null
  created_at: string
  token?: string
}

export interface WebhookEndpoint {
  id: string
  name?: string
  url: string
  events: string[]
  is_active: boolean
  secret?: string | null
  phone_number_ids?: string[]
  created_at: string
}

export interface IntegrationStatus {
  connected: boolean
  account?: string | null
  email?: string | null
  shop?: string | null
  connected_at?: string | null
  [key: string]: unknown
}

// ─── Settings / team ─────────────────────────────────────────────────────────
export interface Team {
  id: string
  name: string
  description?: string | null
  members?: { id: string; name: string; email?: string }[]
  members_count?: number
  created_at?: string
}

export interface NotificationItem {
  id: string
  type: string
  title: string
  body?: string | null
  link?: string | null
  read_at: string | null
  created_at: string
}

export interface BusinessHoursDay {
  day: "monday" | "tuesday" | "wednesday" | "thursday" | "friday" | "saturday" | "sunday"
  enabled: boolean
  start: string
  end: string
}

export interface BusinessHours {
  timezone: string
  enabled?: boolean
  days: BusinessHoursDay[]
  away_message?: string | null
}

export interface WhatsAppBusinessAccount {
  id?: string
  waba_id?: string | null
  phone_number_id?: string | null
  display_phone_number?: string | null
  verified_name?: string | null
  quality_rating?: string | null
  messaging_limit_tier?: string | null
  about?: string | null
  address?: string | null
  description?: string | null
  email?: string | null
  websites?: string[]
  vertical?: string | null
  profile_picture_url?: string | null
  status?: string | null
}

export interface Plan {
  id: string
  name: string
  description?: string | null
  price_monthly?: number
  price_yearly?: number
  currency?: string
  features?: string[]
  limits?: Record<string, number | null>
  is_popular?: boolean
}

export interface Subscription {
  id: string
  plan?: Plan | null
  plan_id?: string
  status: string
  billing_cycle?: "monthly" | "yearly" | string
  current_period_end?: string | null
  trial_ends_at?: string | null
  cancel_at_period_end?: boolean
}

/** initiated | ringing | answered (live) · ended | missed | rejected | failed (terminal) */
export type CallStatus = "initiated" | "ringing" | "answered" | "ended" | "missed" | "rejected" | "failed"

export interface Call {
  id: string
  conversation_id?: string | null
  contact_id?: string | null
  direction: "inbound" | "outbound"
  status: string
  meta_call_id?: string | null
  contact?: { id: string; name: string; phone?: string } | null
  agent?: { id: string; name: string } | null
  /** Caller's WebRTC offer (inbound calls, while ringing). */
  offer_sdp?: string | null
  /** Meta's WebRTC answer to our offer (outbound calls, while live). */
  answer_sdp?: string | null
  duration_seconds?: number | null
  started_at?: string | null
  answered_at?: string | null
  ended_at?: string | null
  error?: string | null
  created_at: string
}

/** `call.updated` realtime payload. */
export interface CallUpdatedEvent {
  call?: Call
  /** Present when Meta's answer SDP just arrived for an outbound call. */
  sdp?: string
  sdp_type?: "answer"
  /** SDPs were too large for the websocket: fetch GET /calling/calls/{id}. */
  sdp_omitted?: boolean
  /** Call-permission reply events carry no call. */
  type?: "permission"
  /** Permission reply: "accept" | "reject". */
  response?: string | null
}

export interface InitiateCallResult {
  call: Call | null
  permission_requested: boolean
  permission?: string
  message?: string
}

export interface Group {
  id: string
  name: string
  description?: string | null
  participants_count?: number
  invite_link?: string | null
  picture_url?: string | null
  unread_count?: number
  last_message_at?: string | null
  created_at: string
}

export interface KnowledgeBase {
  id: string
  name: string
  description?: string | null
  entries_count?: number
  categories?: { id: string; name: string }[]
  created_at: string
}

export interface KnowledgeEntry {
  id: string
  question?: string | null
  title?: string | null
  answer?: string | null
  content?: string | null
  category_id?: string | null
  created_at: string
}

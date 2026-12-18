/* Domain models as returned by the OmniConnect API (snake_case, UUID ids).
   Fields the UI does not strictly need are optional so the UI degrades
   gracefully while the Laravel API is built in parallel. */

import type { Channel } from "@/lib/channels"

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
  /** Interface language: en, hi or es. */
  language?: string | null
  /** One of the OmniConnect team members who answer the support tickets of every workspace. */
  is_support_agent?: boolean
  roles?: Role[]
  status?: string
  two_factor_enabled?: boolean
  last_login_at?: string | null
  created_at?: string
  /** Member listings (/users): the business owner, their teams and pending-invite expiry. */
  is_owner?: boolean
  teams?: { id: string; name: string }[]
  invitation_expires_at?: string | null
  /** Channel keys the member is limited to; null = every channel (always for owners and administrators). */
  channel_access?: string[] | null
}

export interface Business {
  id: string
  name: string
  logo_url?: string | null
  timezone?: string | null
  currency?: string | null
  /** Currency of deal values. */
  crm_currency?: string | null
  /** False until the owner finishes (or skips) /onboarding; derived from onboarding_completed_at. */
  onboarding_completed?: boolean
  onboarding_completed_at?: string | null
  whatsapp_connected?: boolean
  roles?: Role[]
}

/** A workspace the signed-in user belongs to (`accounts` on auth payloads and /auth/me). */
export interface WorkspaceAccount {
  business_id: string
  business_code?: string | null
  name: string
  logo_url?: string | null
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
  accounts?: WorkspaceAccount[]
  /** Server capabilities (same object as `GET /auth/config`). */
  features?: ServerFeatures
  /** Social sign-in created a new account. */
  is_new_user?: boolean
}

export interface ServerFeatures {
  /** An LLM provider is configured; AI endpoints return 501 when false. */
  ai_enabled: boolean
  /** AI image generation is configured. */
  ai_image_enabled: boolean
  /** Sign-up asks for an e-mail verification code. */
  signup_email_otp: boolean
}

export interface Me {
  user: User
  business: Business | null
  roles: Role[]
  features?: ServerFeatures
  accounts?: WorkspaceAccount[]
}

// ─── Contacts ────────────────────────────────────────────────────────────────
export interface ContactAttribute {
  key: string
  value: string
}
export type LifecycleStage = "lead" | "opportunity" | "customer"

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
  /** Unsubscribed from campaign mail; other channels still send campaigns. */
  email_opted_out?: boolean
  is_blocked?: boolean
  /** No alerts for this contact's messages; they still arrive in the inbox. */
  is_muted?: boolean
  company?: string | null
  lifecycle_stage?: LifecycleStage | null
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
  email?: string | null
  source?: string | null
  allow_campaign?: boolean
}

export interface Conversation {
  id: string
  contact_id: string
  contact: ConversationContact | null
  channel?: Channel
  /** Website chats only. */
  web_visitor?: { widget_name: string | null; page_url: string | null; last_seen_at: string | null } | null
  status: ConversationStatus
  folder?: "unassigned" | "assigned" | "all"
  assignee_id: string | null
  assignee_name?: string | null
  team_id?: string | null
  teams?: { id: string; name: string }[]
  is_bot_active?: boolean
  ai_agent_active?: boolean
  ai_chatbot_id?: string | null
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
  channels?: Partial<Record<"all" | Channel, { total: number; unread: number }>>
  /** Channels offered as inbox tabs: the ones this member may work on that are set up or have chats. */
  channel_tabs?: Channel[]
}

export interface MessageMedia {
  url: string
  mime_type?: string
  file_name?: string | null
  size_bytes?: number | null
  caption?: string | null
}

export interface MessageReaction {
  emoji: string
  by?: "contact" | "business" | string
  user_id?: string | null
  at?: string
}

export interface Message {
  id: string
  conversation_id: string
  direction: MessageDirection
  type: MessageType
  text: string | null
  media?: MessageMedia | null
  template?: { name: string; language?: string; body?: string; variables?: Record<string, string> } | null
  interactive?: { buttons?: string[]; variant?: string; flow_response?: Record<string, unknown> } | null
  /** Set on the first message of a chat that came from a click-to-WhatsApp ad or post. */
  referral?: { source_type?: string; source_id?: string; headline?: string; body?: string } | null
  location?: { latitude: number; longitude: number; name?: string | null; address?: string | null } | null
  /** `[{emoji, by: "contact"|"business", user_id?, at}]` from the API. */
  reactions?: MessageReaction[] | Record<string, string> | null
  /** Email chats: the headers. has_html: the layout can be shown (GET /email/messages/{id}/html). */
  email?: { subject?: string; from?: string; from_name?: string; to?: string[]; cc?: string[]; automated?: string; attachment?: boolean; has_html: boolean } | null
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
  usage_count?: number
  last_used_at?: string | null
  /** With auto_reply on, a customer message matching these words is answered with this response. */
  trigger_keywords?: string[] | null
  match_type?: "contains" | "exact" | "fuzzy"
  /** Channels it is offered and auto-replies on (whatsapp, webchat, telegram…); null = every channel. */
  channels?: string[] | null
  auto_reply?: boolean
  is_active?: boolean
  /** One file sent with the text (POST /uploads id); null on update removes it. */
  media_id?: string | null
  media?: UploadedMedia | null
  created_at?: string
}

/** A file stored by POST /uploads. */
export interface UploadedMedia {
  id: string
  url: string
  mime_type?: string | null
  file_name?: string | null
  size?: number
  media_type?: "image" | "video" | "audio" | "document" | "sticker"
}

// ─── Campaigns & templates ────────────────────────────────────────────────────
/** `Campaign::STATUSES` on the API. */
export type CampaignStatus = "draft" | "scheduled" | "sending" | "sent" | "failed" | "paused" | "cancelled"
export type CampaignAudienceType = "segment" | "contact_list" | "all_contacts" | "tags"

export interface Campaign {
  id: string
  name: string | null
  channel?: string
  campaign_type?: "single_send" | "drip" | string
  audience_type?: CampaignAudienceType | string
  segment_id?: string | null
  tag_ids?: string[] | null
  reach_method?: "template" | "session_message" | string | null
  /** The text of a `session_message` campaign, with its wordings and contact fields. */
  message_body?: string | null
  drip?: { id: string; name: string } | null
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
  /** Clicks on tracked links in the campaign's template. */
  website_clicks?: number
  channel_connection_id?: string | null
  fallback_channels?: string[] | null
  fallback_after_minutes?: number | null
  media_upload_id?: string | null
  /** The channels in the order they are tried. */
  channels?: CampaignChannelRef[]
  /** Detail only: recipients per channel that took (or last tried) their message. */
  channel_stats?: { channels: CampaignChannelStat[]; via_fallback: number }
  published_at?: string | null
  created_at: string
}

/** A row of `GET /campaigns/{id}/recipients` (`data.recipients[]`). */
export interface CampaignRecipient {
  contact_id: string
  name?: string | null
  country_code?: string | null
  contact_no?: string | null
  wa_id?: string | null
  status: string
  message_id?: string | null
  sent_at?: string | null
  delivered_at?: string | null
  read_at?: string | null
  failed_at?: string | null
  skip_reason?: string | null
  error_code?: string | number | null
  error_message?: string | null
  /** Drip campaigns: the step the row belongs to. */
  step?: number | null
  /** "whatsapp" or the channel connection that took (or last tried) the message. */
  channel?: string | null
  channel_type?: string | null
  /** Every channel tried, in order. */
  attempts?: CampaignAttempt[]
}

export interface CampaignChannelRef {
  key: string
  /** Null when the connection was removed. */
  channel: string | null
  name: string | null
  is_fallback: boolean
  available: boolean
  reason: string | null
}

export interface CampaignChannelStat {
  key: string
  sent: number
  delivered: number
  read: number
  failed: number
  skipped: number
  pending: number
}

export interface CampaignAttempt {
  channel?: string
  channel_type?: string
  outcome: "sent" | "failed" | "skipped" | "not_delivered"
  reason?: string
  error_code?: string
  error_message?: string
  at: string
}

/** `GET /campaigns/channels` row. */
export interface CampaignChannelOption {
  key: string
  channel: string
  name: string
  connection_id: string | null
  /** any_number / any_address: anyone with a number (address); existing_contacts: only people who wrote to it. */
  reach: "any_number" | "any_address" | "existing_contacts"
  /** always: only within 24 hours of the customer's last message; written_only: templates reach anyone. */
  window: "always" | "written_only" | "none"
  supports_media: boolean
  supports_templates: boolean
  rate_per_second: number
  can_send: boolean
  reason: string | null
}

/** `GET /campaigns/overview/stats` → message-ledger counters. */
export interface CampaignStats {
  counters: {
    sent: number
    delivered: number
    read: number
    replied: number
    sending: number
    failed: number
    processing: number
    queued: number
  }
}

/** `GET /campaigns/overview/limits`. */
export interface CampaignLimits {
  daily_limit?: { limit: number | null; used: number; tier?: string | null }
  consecutive_days?: { count: number; window: number; days: { date: string; active: boolean }[] }
  messaging_quality?: { rating?: string | null }
  monthly_plan?: { limit: number | null; used: number }
}

/** `POST /campaigns/audience/counts`. */
export interface CampaignAudienceCounts {
  audience_total: number
  eligible_count: number
  opted_out_count: number
  blocked_count: number
  invalid_number_count: number
  /** Of the eligible contacts: wrote in the last 24 hours, so a message that is not a template can reach them. */
  window_open_count: number
  /** Asked with channels: who allows campaigns, who any channel reaches now, and each channel's reach. */
  consented_count?: number
  reachable_count?: number
  channels?: { key: string; channel: string | null; name: string | null; reachable_count: number; new_count: number; reason: string | null }[]
}

export type TemplateCategory = "MARKETING" | "UTILITY" | "AUTHENTICATION"
export type TemplateButton =
  | { type: "QUICK_REPLY"; text: string }
  | { type: "URL"; text: string; url: string; example?: string[] }
  | { type: "PHONE_NUMBER"; text: string; phone_number: string }
  | { type: "COPY_CODE"; text?: string; example?: string }

export interface TemplateComponent {
  type: "HEADER" | "BODY" | "FOOTER" | "BUTTONS" | "CAROUSEL"
  /** Our link to the file in a media header; Meta never sees it. */
  media_url?: string
  /** Carousel only. */
  cards?: { components: TemplateComponent[] }[]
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
/** A rule condition inside filter_conditions.groups[].conditions (RuleFilter). Built-ins are `locked`. */
export interface RuleCondition {
  id: string
  type: "incoming-message" | "no-keyword-match" | "message-type" | "contact-initiates-chat" | "timestamp" | "contact" | "contact-attribute" | string
  value?: Record<string, unknown>
  locked?: boolean
}

export interface RuleFilterConditions {
  groups?: { id: string; conditions: RuleCondition[] }[]
  totalConditions?: number
  description?: string
  priority?: number
  /** Legacy flat format (public API): match = keyword | first_message | no_agent_reply | outside_hours | any. */
  match?: string
  keyword?: string
  [k: string]: unknown
}

/** GET /rules: one trigger, optional filter, one action (AutomationRule). */
export interface Rule {
  id: string
  name: string
  trigger_type: "new-message" | "attribute-added" | "attribute-changed" | "customer-is-unresponsive" | "payment-received" | string
  attribute_key_id?: string | null
  filter_conditions?: RuleFilterConditions | null
  action_type: string
  action_config?: Record<string, unknown> | null
  is_active: boolean
  built_in?: boolean
  execution_count?: number
  last_executed_at?: string | null
  created_at: string
  updated_at?: string
}

/** One drip step (DripMessage): always an approved template. */
export interface DripStep {
  id?: string
  sort_order: number
  is_enabled?: boolean
  message_template_id: string
  template_language?: string | null
  template_variables?: Record<string, string> | null
  delay_value: number
  delay_unit: "minutes" | "hours" | "days"
  send_between_start?: string | null
  send_between_end?: string | null
  days_of_week?: number[] | null
  message_template?: { id: string; name: string; language?: string; status?: string } | null
}

export interface Drip {
  id: string
  name: string
  stop_on_reply: boolean
  is_active: boolean
  messages?: DripStep[]
  created_at: string
  updated_at?: string
}

/** One sequence step: text (text material), template, or media (media material). */
export interface SequenceStep {
  id?: string
  sort_order: number
  is_enabled?: boolean
  step_type: "text" | "template" | "image" | "video" | "sticker"
  text_material_id?: string | null
  message_template_id?: string | null
  media_material_id?: string | null
  template_language?: string | null
  template_variables?: Record<string, string> | null
  delay_value: number
  delay_unit: "minutes" | "hours" | "days"
  send_between_start?: string | null
  send_between_end?: string | null
  days_of_week?: number[] | null
  text_material?: { id: string; title?: string | null } | null
  media_material?: { id: string; title?: string | null; type?: string; url?: string } | null
  message_template?: { id: string; name: string; language?: string; status?: string } | null
}

export interface Sequence {
  id: string
  name: string
  stop_on_reply: boolean
  is_active: boolean
  steps?: SequenceStep[]
  enrolled_count?: number
  active_count?: number
  created_at: string
  updated_at?: string
}

/** GET /bot/flows(/:id). The list adds the run funnel (triggered / steps_finished / finished). */
export type BotTrigger = "keyword" | "any_message" | "first_message" | "checkout_abandoned" | "manual" | "phone_call"

export interface BotFlow {
  id: string
  name: string
  description?: string | null
  trigger_keywords?: string[] | null
  trigger_match?: "exact" | "contains" | null
  trigger_type?: BotTrigger
  /** Voice flows (trigger_type phone_call): the voice they speak with. */
  voice?: string | null
  /** Voice flows: the phone numbers they answer. */
  phone_lines?: { id: string; name: string; number: string }[]
  is_active?: boolean
  nodes?: BotNode[]
  edges?: BotEdge[]
  /** A live chatbot has changes customers don't see yet. */
  has_draft?: boolean
  /** Those changes; only in the single-chatbot response. */
  draft?: { nodes: BotNode[]; edges: BotEdge[]; updated_at: string | null } | null
  triggered?: number
  steps_finished?: number
  finished?: number
  updated_at?: string
  created_at: string
}

/** A bot_nodes row: node_type + position + the type's columns (content_text, buttons, conditions, …). */
export interface BotNode {
  id: string
  node_type: string
  label?: string | null
  position_x?: number | null
  position_y?: number | null
  is_start_node?: boolean
  media?: { id: string; filename: string; sys_filename: string; media_type: string; url: string } | null
  [column: string]: unknown
}

export interface BotEdge {
  id?: string
  source_node_id: string
  target_node_id: string
  condition_value?: string | null
  label?: string | null
  sort_order?: number | null
}

export type FormFieldType =
  | "short-answer"
  | "paragraph"
  | "dropdown"
  | "single-choice"
  | "multi-choice"
  | "rating"
  | "date"
  | "opt-in"
  | "large-heading"
  | "small-text"

export interface WhatsAppFlowScreen {
  id?: string
  title: string
  subtitle?: string | null
  button_label: string
  fields: { id?: string; type: FormFieldType; label: string; required: boolean; supporting_text?: string | null; options?: (string | null)[] }[]
}

export interface WhatsAppFlow {
  id: string
  name: string
  description?: string | null
  screens?: WhatsAppFlowScreen[]
  /** Written as JSON or built in Meta: saving `screens` replaces that document. */
  custom_json?: boolean
  updated_at?: string
  status: "DRAFT" | "PUBLISHED" | "DEPRECATED" | string
  categories?: string[]
  meta_flow_id?: string | null
  json?: unknown
  preview_url?: string | null
  /** Answers from customers (tests excluded). Only on the list. */
  submissions_count?: number
  created_at: string
}

/** `GET /whatsapp-flows/{id}/submissions` row. */
export interface FlowSubmission {
  id: string
  contact_id: string
  contact_name?: string | null
  contact_phone?: string | null
  conversation_id?: string | null
  answers: Record<string, unknown>
  is_test: boolean
  submitted_at: string | null
}

/** `GET /leads` row: someone who wrote after tapping an ad or post. */
export interface AdLead {
  id: string
  /** Null for a form lead without a phone number. */
  contact_id: string | null
  contact_name?: string | null
  contact_phone?: string | null
  conversation_id?: string | null
  source_type: "ad" | "post" | "form"
  source_id?: string | null
  source_url?: string | null
  headline?: string | null
  body?: string | null
  referred_at: string | null
  /** Instant Form leads: what the person filled in. */
  form_id?: string | null
  email?: string | null
  answers?: { name: string; values: string[] }[] | null
}

/** `GET /bot/flows/{id}/runs` row. */
export interface BotRun {
  id: string
  status: "running" | "completed" | "handed_off" | "expired" | "error" | "replaced"
  step_count: number
  started_at: string | null
  ended_at?: string | null
  duration_seconds?: number | null
  conversation_id?: string | null
  contact_name?: string | null
}

// ─── Commerce ────────────────────────────────────────────────────────────────
/** `GET /products` row. Money fields arrive as decimal strings ("999.00"). */
export interface Product {
  id: string
  name: string
  description?: string | null
  price: number | string | null
  sale_price?: number | string | null
  currency?: string | null
  image_url?: string | null
  sku?: string | null
  stock?: number | null
  availability?: "in_stock" | "out_of_stock" | string
  is_active?: boolean
  retailer_id?: string | null
  meta_synced_at?: string | null
  meta_sync_error?: string | null
  /** "woocommerce" for products copied from the store; null for those added here. */
  source?: string | null
  product_url?: string | null
  created_at: string
  updated_at?: string
}

export interface DiscountCode {
  id: string
  code: string
  type: "percent" | "fixed"
  value: string
  /** Set on fixed amounts. */
  currency: string | null
  min_order_amount: string | null
  max_uses: number | null
  once_per_customer: boolean
  expires_at: string | null
  is_active: boolean
  woocommerce_coupon_id: string | null
  /** Why the code is not in the connected store. */
  store_error: string | null
  /** Set once the code was copied into the connected Shopify store. */
  shopify_discount_id?: string | null
  /** Why the code is not in the Shopify store (e.g. reconnect to allow discounts). */
  shopify_error?: string | null
  uses_count?: number
  created_at: string
}

export interface OrderItem {
  id?: string
  retailer_id?: string
  name: string | null
  quantity: number
  price: number | string
  currency?: string | null
}
/** `GET /orders` row: a WhatsApp catalog order or one added by hand. */
export interface Order {
  id: string
  contact_id?: string | null
  contact_name?: string | null
  contact_phone?: string | null
  conversation_id?: string | null
  items?: OrderItem[]
  total_amount: number | string | null
  discount_code?: string | null
  discount_amount?: number | string | null
  shipping_amount?: number | string | null
  currency?: string | null
  note?: string | null
  shipping_address?: string | null
  /** pending | processing | completed | cancelled */
  status: string
  /** unpaid | paid | refunded */
  payment_status?: string
  payment_method?: string | null
  payment_provider?: string | null
  payment_link_url?: string | null
  /** whatsapp | manual (null on older WhatsApp orders) */
  source?: string | null
  ordered_at?: string | null
  created_at: string
}

/** A Razorpay or Creem payment request (link / QR). `amount` is in major units. */
export interface PaymentRequest {
  id: string
  kind: "payment_link" | "qr_code"
  amount: number | null
  amount_received?: number
  currency?: string
  name?: string | null
  description?: string | null
  /** active | paid | expired | cancelled */
  status: string
  usage?: string
  source?: string
  short_url?: string | null
  checkout_url?: string | null
  image_url?: string | null
  contact_id?: string | null
  conversation_id?: string | null
  contact?: { id: string; name: string; phone?: string | null; wa_id?: string | null } | null
  expires_at?: string | null
  paid_at?: string | null
  last_error?: string | null
  created_at: string
}

/** A captured payment. Razorpay rows carry *_paise, Creem rows *_cents (minor units). */
export interface PaymentTransaction {
  id: string
  razorpay_payment_id?: string
  creem_transaction_id?: string
  amount_paise?: number
  amount_cents?: number
  refunded_amount_paise?: number
  refunded_amount_cents?: number
  currency?: string
  /** captured | partially_refunded | refunded | disputed */
  status: string
  method?: string | null
  vpa?: string | null
  payer_email?: string | null
  payer_name?: string | null
  contact?: { id: string; name: string } | null
  payment_request?: { id: string; kind: string; description?: string | null } | null
  creem_payment_request?: { id: string; kind: string; description?: string | null } | null
  created_at: string
}

// ─── Connectors ──────────────────────────────────────────────────────────────
/** GET /connectors/api/tokens row; `token` (raw value) is only present in the create response. */
export interface ApiToken {
  id: string
  name: string
  /** Display hint, e.g. `wa_live_AbCd1234`. */
  token_prefix: string
  scopes: string[]
  /** IP addresses / CIDR ranges that may use the token; empty = any. */
  allowed_ips?: string[]
  status: "active" | "paused" | "expired" | "revoked"
  is_active?: boolean
  last_used_at?: string | null
  expires_at?: string | null
  revoked_at?: string | null
  usage_count?: number
  created_at: string
  token?: string
}

/** GET /connectors/webhooks row. */
export interface WebhookEndpoint {
  id: string
  name?: string | null
  url: string
  status: "enabled" | "disabled"
  event_types: string[]
  /** HMAC-SHA256 signing secret (whsec_…). */
  secret?: string | null
  signature_header?: string
  /** From the last three finished deliveries; null before the first one. */
  health?: "healthy" | "degraded" | "failing" | null
  last_dispatched_at?: string | null
  created_at: string
  updated_at?: string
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
  is_default?: boolean
  color?: string | null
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
  /** agent_hangup | customer_hangup | rejected | no_answer | failed (null on older calls). */
  end_reason?: string | null
  error?: string | null
  /** Null when the call isn't written out. */
  transcript_status?: "working" | "ready" | "failed" | null
  /** Only on a single call; `at` is seconds from the start. */
  transcript?: { speaker: "agent" | "customer"; at: number; text: string }[] | null
  transcript_error?: string | null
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
  /** Entries the AI agent reads. */
  active_entries_count?: number
  sources_count?: number
  categories?: { id: string; name: string }[]
  created_at: string
  updated_at?: string | null
}

export interface KnowledgeEntry {
  id: string
  question?: string | null
  title?: string | null
  answer?: string | null
  content?: string | null
  category_id?: string | null
  /** Inactive entries are kept but the AI agent ignores them. */
  is_active?: boolean
  created_at: string
}

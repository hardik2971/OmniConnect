import {
  BellOff, BellPlus, BellRing, Bot, CircleCheck, CircleStop, ClipboardList, Clock, CreditCard, FileSpreadsheet, FileText, GitBranch, Globe, Grid3x3, Hash,
  HelpCircle, Hourglass, IndianRupee, Kanban, MessageSquareText, Mic, Music, Package, PackageSearch, PenLine, PhoneForwarded, PhoneOff, PlayCircle,
  ShoppingBag, Tags, UserRoundCheck, Users, Voicemail, Volume2, Workflow, type LucideIcon,
} from "lucide-react"
import type { BotTrigger } from "@/types/models"
import { translate } from "@/lib/i18n"

/** The engine's node types (BotNode::TYPES) plus the builder-only Start node. */
export type EngineNodeType =
  | "message" | "question" | "condition" | "whatsapp_flow" | "google_sheet" | "webhook" | "subscribe" | "unsubscribe"
  | "update_attribute" | "set_tags" | "assign_team" | "assign_user" | "trigger_chatbot" | "update_chat_status"
  | "template" | "time_delay" | "catalog" | "product" | "start-ai-agent" | "notify_number" | "collect_payment"
  | "collect_payment_creem" | "wait_reply" | "end_session" | "search_product" | "create_deal"
  | VoiceNodeType
/** Steps of a voice flow (BotNode::VOICE_TYPES). */
export type VoiceNodeType =
  | "voice_say" | "voice_play" | "voice_menu" | "voice_digits" | "voice_speech" | "voice_bot" | "voice_transfer"
  | "voice_hours" | "voice_record" | "voice_hangup"
export type BotNodeKind = "start" | EngineNodeType

export const VOICE_KINDS: VoiceNodeType[] = [
  "voice_say", "voice_play", "voice_menu", "voice_digits", "voice_speech", "voice_bot", "voice_transfer", "voice_hours", "voice_record", "voice_hangup",
]
/** Chat steps that also work on a phone call. */
const VOICE_SHARED: BotNodeKind[] = ["condition", "update_attribute"]
export const isVoiceKind = (k: string): k is VoiceNodeType => (VOICE_KINDS as string[]).includes(k)
/** Whether a step can be used in a voice flow (voice) or a chatbot (not voice). */
export const fitsFlow = (k: BotNodeKind, voice: boolean) => k !== "start" && (voice ? isVoiceKind(k) || VOICE_SHARED.includes(k) : !isVoiceKind(k))
/** Keys a caller can press in a keypad menu. */
export const MENU_KEYS = ["1", "2", "3", "4", "5", "6", "7", "8", "9", "0", "*", "#"]
export type MenuOption = { key: string; label?: string }
type VoiceSettings = {
  voice?: string | null
  options?: MenuOption[]
  timeout?: number
  retries?: number
  max_digits?: number
  finish_on_key?: string
  number?: string
  caller_id?: "line" | "caller"
  dial_timeout?: number
  voice_bot_id?: string | null
  max_length?: number
  beep?: boolean
  invalid_text?: string
  no_input_text?: string
}
export const voiceSettings = (d: Record<string, unknown>): VoiceSettings =>
  d.voice_settings && typeof d.voice_settings === "object" && !Array.isArray(d.voice_settings) ? (d.voice_settings as VoiceSettings) : {}
export const menuOptions = (d: Record<string, unknown>): MenuOption[] => {
  const seen = new Set<string>()
  return (Array.isArray(voiceSettings(d).options) ? voiceSettings(d).options! : []).filter((o) => o && MENU_KEYS.includes(o.key) && !seen.has(o.key) && !!seen.add(o.key))
}
/** A number to transfer to: + and the country code. */
export const isPhoneNumber = (v: unknown) => typeof v === "string" && /^\+[\d\s()-]{8,24}$/.test(v.trim()) && v.replace(/\D/g, "").length >= 8 && v.replace(/\D/g, "").length <= 15

/** The Start node is drawn by the builder only; whatever it points at is saved as is_start_node. */
export const START_ID = "__start__"

export interface NodeSpec {
  kind: BotNodeKind
  label: string
  description: string
  icon: LucideIcon
  group: "Send" | "Ask" | "Logic" | "Act" | "Integrations" | "Speak" | "Listen" | "Call"
  tone: "primary" | "accent" | "info" | "warning" | "danger" | "neutral"
  defaults: () => Record<string, unknown>
}

const payment = () => ({
  content_text: "Here is your payment link.",
  payment_source: "create",
  payment_kind: "payment_link",
  payment_amount_mode: "fixed",
  payment_amount: null,
  payment_amount_variable: "",
  payment_description: "",
  payment_expiry_minutes: 30,
})

export const NODE_SPECS: Record<BotNodeKind, NodeSpec> = {
  start: { kind: "start", label: "Start", description: "Where every conversation enters", icon: PlayCircle, group: "Logic", tone: "primary", defaults: () => ({}) },
  message: {
    kind: "message", label: "Message", description: "Text, media and up to 3 reply buttons", icon: MessageSquareText, group: "Send", tone: "primary",
    defaults: () => ({ content_text: "", buttons: [], media_items: [], media_with_caption: true }),
  },
  template: { kind: "template", label: "Template", description: "Send an approved template", icon: FileText, group: "Send", tone: "primary", defaults: () => ({ template_id: "" }) },
  catalog: { kind: "catalog", label: "Catalog", description: "Send a product set from your catalog", icon: ShoppingBag, group: "Send", tone: "primary", defaults: () => ({ catalog_set_ids: [], content_text: "", label: "" }) },
  product: { kind: "product", label: "Products", description: "Send selected catalog products", icon: Package, group: "Send", tone: "primary", defaults: () => ({ product_ids: [] }) },
  whatsapp_flow: {
    kind: "whatsapp_flow", label: "WhatsApp Flow", description: "Open a published form and save the answers", icon: ClipboardList, group: "Ask", tone: "accent",
    defaults: () => ({ whatsapp_flow_id: "", content_text: "", header_text: "", footer_text: "", button_text: "Open", fallback_enabled: false, fallback_message: "" }),
  },
  question: {
    kind: "question", label: "Question", description: "Ask and save the answer", icon: HelpCircle, group: "Ask", tone: "accent",
    defaults: () => ({ content_text: "", input_type: "text", choice_source: "manual", choices: [], save_variable: "" }),
  },
  collect_payment: { kind: "collect_payment", label: "Collect payment", description: "Razorpay link or UPI QR, waits for payment", icon: IndianRupee, group: "Ask", tone: "accent", defaults: payment },
  collect_payment_creem: { kind: "collect_payment_creem", label: "Collect payment (Creem)", description: "Creem checkout, waits for payment", icon: CreditCard, group: "Ask", tone: "accent", defaults: payment },
  search_product: {
    kind: "search_product", label: "Search products", description: "Find products by what the customer wrote", icon: PackageSearch, group: "Send", tone: "primary",
    defaults: () => ({ search_source: "message", search_variable: "", search_limit: 5, content_text: "Here is what we have:", save_variable: "" }),
  },
  wait_reply: {
    kind: "wait_reply", label: "Wait for a reply", description: "Continue when the customer writes, or after a while", icon: Hourglass, group: "Logic", tone: "warning",
    defaults: () => ({ wait_minutes: 60, save_variable: "" }),
  },
  end_session: { kind: "end_session", label: "End chatbot", description: "Say goodbye and stop here", icon: CircleStop, group: "Logic", tone: "warning", defaults: () => ({ content_text: "" }) },
  create_deal: {
    kind: "create_deal", label: "Create deal", description: "Add the customer to a sales pipeline", icon: Kanban, group: "Act", tone: "info",
    defaults: () => ({ deal_pipeline_id: "", deal_stage_id: "", deal_title: "{{name}}", deal_value: "" }),
  },
  condition: {
    kind: "condition", label: "Condition", description: "Branch on an answer, attribute or tag", icon: GitBranch, group: "Logic", tone: "warning",
    defaults: () => ({ conditions: [{ variable: "", operator: "equals", value: "" }] }),
  },
  time_delay: { kind: "time_delay", label: "Delay", description: "Wait before continuing", icon: Clock, group: "Logic", tone: "warning", defaults: () => ({ delay_seconds: 60 }) },
  trigger_chatbot: { kind: "trigger_chatbot", label: "Start another chatbot", description: "Hand the chat to a different flow", icon: Workflow, group: "Logic", tone: "warning", defaults: () => ({ trigger_flow_id: "" }) },
  assign_user: { kind: "assign_user", label: "Assign agent", description: "Hand the chat to a teammate", icon: UserRoundCheck, group: "Act", tone: "info", defaults: () => ({ assigned_user_id: "" }) },
  assign_team: { kind: "assign_team", label: "Assign team", description: "Route the chat to a team", icon: Users, group: "Act", tone: "info", defaults: () => ({ team_ids: [], assignment_type: "round_robin" }) },
  update_chat_status: { kind: "update_chat_status", label: "Chat status", description: "Mark the chat open, pending or solved", icon: CircleCheck, group: "Act", tone: "info", defaults: () => ({ chat_status: "pending" }) },
  set_tags: { kind: "set_tags", label: "Add tags", description: "Tag the conversation", icon: Tags, group: "Act", tone: "info", defaults: () => ({ tags: [] }) },
  update_attribute: {
    kind: "update_attribute", label: "Update attribute", description: "Save a value on the contact or in a variable", icon: PenLine, group: "Act", tone: "info",
    defaults: () => ({ attribute_updates: [{ type: "custom_attribute", attribute: "", value: "" }] }),
  },
  subscribe: { kind: "subscribe", label: "Subscribe", description: "Opt the contact in to campaigns", icon: BellPlus, group: "Act", tone: "info", defaults: () => ({}) },
  unsubscribe: { kind: "unsubscribe", label: "Unsubscribe", description: "Opt the contact out of campaigns", icon: BellOff, group: "Act", tone: "info", defaults: () => ({}) },
  "start-ai-agent": { kind: "start-ai-agent", label: "AI agent", description: "Hand the chat to the AI agent", icon: Bot, group: "Act", tone: "accent", defaults: () => ({}) },
  notify_number: {
    kind: "notify_number", label: "Notify a number", description: "Alert your team on WhatsApp", icon: BellRing, group: "Act", tone: "info",
    defaults: () => ({
      notify_country_code: "91", notify_phone: "", notify_message_type: "custom_text", content_text: "", notify_template_id: "",
      notify_template_variables: {}, notify_fallback_template_id: "", notify_fallback_template_variables: {},
    }),
  },
  webhook: {
    kind: "webhook", label: "Webhook", description: "Call your API and save the response", icon: Globe, group: "Integrations", tone: "neutral",
    defaults: () => ({
      webhook_url: "", webhook_method: "POST", webhook_headers: [], webhook_query_params: [], webhook_body_type: "raw",
      webhook_body_content_type: "application/json", webhook_body_template: "", webhook_expected_statuses: [], webhook_response_variables: [],
    }),
  },
  google_sheet: {
    kind: "google_sheet", label: "Google Sheet", description: "Append a row to a spreadsheet", icon: FileSpreadsheet, group: "Integrations", tone: "neutral",
    defaults: () => ({ spreadsheet_id: "", spreadsheet_name: "", sheet_name: "Sheet1", data_action: "append", row_values: [{ name: "Phone", value: "{{phone}}" }] }),
  },
  voice_say: { kind: "voice_say", label: "Say", description: "Read words aloud to the caller", icon: Volume2, group: "Speak", tone: "primary", defaults: () => ({ content_text: "", voice_settings: {} }) },
  voice_play: { kind: "voice_play", label: "Play audio", description: "Play an MP3 or WAV file", icon: Music, group: "Speak", tone: "primary", defaults: () => ({ media_items: [] }) },
  voice_menu: {
    kind: "voice_menu", label: "Keypad menu", description: "Press 1 for…, each key its own path", icon: Grid3x3, group: "Listen", tone: "accent",
    defaults: () => ({ content_text: "", voice_settings: { options: [{ key: "1", label: "" }, { key: "2", label: "" }], timeout: 6, retries: 2 } }),
  },
  voice_digits: {
    kind: "voice_digits", label: "Collect digits", description: "Save keys typed by the caller", icon: Hash, group: "Listen", tone: "accent",
    defaults: () => ({ content_text: "", save_variable: "", voice_settings: { max_digits: 6, finish_on_key: "#", timeout: 6, retries: 2 } }),
  },
  voice_speech: {
    kind: "voice_speech", label: "Speech question", description: "Ask and save what the caller says", icon: Mic, group: "Listen", tone: "accent",
    defaults: () => ({ content_text: "", save_variable: "", voice_settings: { timeout: 6, retries: 1 } }),
  },
  voice_hours: { kind: "voice_hours", label: "Business hours", description: "One path when you're open, one when closed", icon: Clock, group: "Logic", tone: "warning", defaults: () => ({}) },
  voice_transfer: {
    kind: "voice_transfer", label: "Transfer to number", description: "Connect the caller with a person", icon: PhoneForwarded, group: "Call", tone: "info",
    defaults: () => ({ voice_settings: { number: "", caller_id: "line", dial_timeout: 25 } }),
  },
  voice_record: {
    kind: "voice_record", label: "Record voicemail", description: "The caller leaves a message", icon: Voicemail, group: "Call", tone: "info",
    defaults: () => ({ content_text: "Please leave a message after the tone.", voice_settings: { max_length: 120, beep: true } }),
  },
  voice_bot: { kind: "voice_bot", label: "Connect to voice bot", description: "A voice bot holds the rest of the call", icon: Bot, group: "Call", tone: "info", defaults: () => ({ voice_settings: { voice_bot_id: "" } }) },
  voice_hangup: { kind: "voice_hangup", label: "Hang up", description: "Say goodbye and end the call", icon: PhoneOff, group: "Call", tone: "warning", defaults: () => ({ content_text: "" }) },
}

export const PALETTE_GROUPS: NodeSpec["group"][] = ["Send", "Ask", "Speak", "Listen", "Logic", "Act", "Call", "Integrations"]

export function isNodeKind(v: unknown): v is BotNodeKind {
  return typeof v === "string" && v in NODE_SPECS
}

export const CONDITION_OPERATORS: Record<string, string> = {
  equals: "is",
  not_equals: "is not",
  contains: "contains",
  greater_than: "is greater than",
  less_than: "is less than",
}

export const TAG_OPERATORS: Record<string, string> = { has: "has the tag", has_not: "doesn't have the tag" }

/** What starts a live chatbot. */
export const TRIGGERS: Record<BotTrigger, { label: string; hint: string }> = {
  keyword: { label: "A keyword", hint: "A customer message matching one of the keywords below starts it." },
  first_message: { label: "The first message of a new customer", hint: "Starts once, when someone writes to you for the first time." },
  any_message: { label: "Any message", hint: "Starts when nobody on your team handles the chat, at most once a day per customer." },
  checkout_abandoned: { label: "An abandoned cart", hint: "Starts when a connected store reports a cart left behind. The first step must be a template; {{recovery_url}}, {{order_total}} and {{customer_name}} are filled in." },
  manual: { label: "Only when started by hand", hint: "Runs from a rule, another chatbot or a teammate." },
  phone_call: { label: "An incoming phone call", hint: "Answers calls to the phone numbers you choose below." },
}

type Data = Record<string, unknown>
export const strings = (v: unknown): string[] => (Array.isArray(v) ? v.filter((x): x is string => typeof x === "string") : [])
export const rows = <T,>(v: unknown): T[] => (Array.isArray(v) ? (v.filter((x) => x && typeof x === "object") as T[]) : [])
export const text = (v: unknown) => (typeof v === "string" ? v.trim() : v === null || v === undefined ? "" : String(v))

export interface Condition {
  /** `tag` looks at the tags of the contact and the chat instead of a variable. */
  source?: "variable" | "tag"
  variable: string
  operator: string
  value: string
}

const ruleReady = (c: Condition) => (c.source === "tag" ? text(c.value) !== "" : text(c.variable) !== "")

function ruleLabel(c: Condition, i: number) {
  if (!ruleReady(c)) return translate("Rule {n}", { n: i + 1 })
  if (c.source === "tag") {
    const not = c.operator === "has_not"
    const key = i === 0 ? (not ? "If not tagged “{value}”" : "If tagged “{value}”") : not ? "Else if not tagged “{value}”" : "Else if tagged “{value}”"
    return translate(key, { value: c.value })
  }
  const op = CONDITION_OPERATORS[c.operator] ? translate(CONDITION_OPERATORS[c.operator]) : c.operator
  return translate(i === 0 ? "If {variable} {operator} “{value}”" : "Else if {variable} {operator} “{value}”", { variable: c.variable, operator: op, value: c.value ?? "" })
}

export function manualChoices(d: Data): string[] {
  const source = text(d.choice_source)
  if (text(d.input_type) !== "choice" || (source !== "" && source !== "manual")) return []
  return strings(d.choices).filter((c) => c.trim())
}

/** Options without a path of their own (or a flow wired before per-option paths) continue here. */
const anyOption = () => ({ id: "default", label: translate("Any other option") })

/**
 * Output handles. The handle id is the edge's condition_value ("next" = none): options → opt_N,
 * condition rules → their index + "default" (Else), webhook statuses → the status + "default",
 * payments → paid / expired / default (couldn't send).
 */
export function outputsFor(kind: BotNodeKind, d: Data): { id: string; label?: string }[] {
  switch (kind) {
    case "trigger_chatbot":
    case "start-ai-agent":
    case "end_session":
    case "voice_bot":
    case "voice_hangup":
      return []
    case "voice_menu":
      return [
        ...menuOptions(d).map((o) => ({ id: o.key, label: text(o.label) ? translate("Press {key}: {label}", { key: o.key, label: text(o.label) }) : translate("Press {key}", { key: o.key }) })),
        { id: "invalid", label: translate("Wrong key") },
        { id: "timeout", label: translate("No key pressed") },
      ]
    case "voice_digits":
      return [{ id: "next", label: translate("Keys entered") }, { id: "timeout", label: translate("Nothing entered") }]
    case "voice_speech":
      return [{ id: "next", label: translate("Answered") }, { id: "timeout", label: translate("No answer") }]
    case "voice_hours":
      return [{ id: "open", label: translate("Open") }, { id: "closed", label: translate("Closed") }]
    case "voice_transfer":
      return [{ id: "no_answer", label: translate("Nobody answers") }]
    case "wait_reply":
      return [{ id: "replied", label: translate("Replied") }, { id: "timeout", label: translate("No reply in time") }]
    case "search_product":
      return [{ id: "found", label: translate("Products found") }, { id: "not_found", label: translate("Nothing found") }]
    case "create_deal":
      return [{ id: "created", label: translate("Deal created") }, { id: "error", label: translate("Couldn't create it") }]
    case "message": {
      const buttons = strings(d.buttons).filter((b) => b.trim())
      return buttons.length ? [...buttons.map((b, i) => ({ id: `opt_${i + 1}`, label: b })), anyOption()] : [{ id: "next" }]
    }
    case "question": {
      const choices = manualChoices(d)
      return choices.length ? [...choices.map((c, i) => ({ id: `opt_${i + 1}`, label: c })), anyOption()] : [{ id: "next" }]
    }
    case "condition":
      return [
        ...rows<Condition>(d.conditions).map((c, i) => ({
          id: String(i),
          label: ruleLabel(c, i),
        })),
        { id: "default", label: translate("Else") },
      ]
    case "webhook": {
      const statuses = strings(d.webhook_expected_statuses)
      return statuses.length ? [...statuses.map((s) => ({ id: s, label: translate("Status {status}", { status: s }) })), { id: "default", label: translate("Any other result") }] : [{ id: "next" }]
    }
    case "collect_payment":
    case "collect_payment_creem":
      return text(d.payment_source) === "saved"
        ? [{ id: "next" }]
        : [{ id: "paid", label: translate("Paid") }, { id: "expired", label: translate("Expired or not paid") }, { id: "default", label: translate("Couldn't send") }]
    default:
      return [{ id: "next" }]
  }
}

/** What a step still needs before the flow can go live (mirrors the API's live check). */
export function missingConfig(kind: BotNodeKind, d: Data): string | null {
  const has = (v: unknown) => (Array.isArray(v) ? v.some((x) => x !== null && x !== "" && !(Array.isArray(x) && !x.length)) : text(v) !== "")
  switch (kind) {
    case "message":
      return !has(d.content_text) && !has(d.media_items) && !has(d.bot_media_id) ? translate("a message or media") : null
    case "question":
      if (!has(d.content_text)) return translate("the question text")
      return text(d.input_type) === "choice" && ["", "manual"].includes(text(d.choice_source)) && !manualChoices(d).length ? translate("answer choices") : null
    case "condition":
      return !rows<Condition>(d.conditions).some(ruleReady) ? translate("at least one rule") : null
    case "wait_reply":
      return !(Number(d.wait_minutes) > 0) ? translate("a waiting time") : null
    case "search_product":
      return text(d.search_source) === "variable" && !has(d.search_variable) ? translate("the answer to search with") : null
    case "webhook":
      return !has(d.webhook_url) ? translate("a URL") : null
    case "google_sheet":
      return !has(d.spreadsheet_id) || !has(d.sheet_name) || !rows<{ name: string }>(d.row_values).some((r) => text(r.name)) ? translate("a spreadsheet, sheet and columns") : null
    case "whatsapp_flow":
      return !has(d.whatsapp_flow_id) ? translate("a WhatsApp Flow") : null
    case "template":
      return !has(d.template_id) ? translate("a template") : null
    case "trigger_chatbot":
      return !has(d.trigger_flow_id) ? translate("a chatbot to start") : null
    case "assign_team":
      return !has(d.team_ids) ? translate("a team") : null
    case "assign_user":
      return !has(d.assigned_user_id) ? translate("an agent") : null
    case "update_chat_status":
      return !has(d.chat_status) ? translate("a status") : null
    case "set_tags":
      return !strings(d.tags).some((t) => t.trim()) ? translate("at least one tag") : null
    case "update_attribute":
      return !rows<{ attribute: string }>(d.attribute_updates).some((u) => text(u.attribute)) ? translate("an attribute to update") : null
    case "time_delay":
      return !(Number(d.delay_seconds) > 0) ? translate("a delay") : null
    case "catalog":
      return !has(d.catalog_set_ids) ? translate("a product set") : null
    case "product":
      return !has(d.product_ids) ? translate("at least one product") : null
    case "notify_number":
      if (!has(d.notify_phone)) return translate("a phone number")
      return text(d.notify_message_type) === "template" ? (!has(d.notify_template_id) ? translate("a template") : null) : !has(d.content_text) ? translate("the alert text") : null
    case "collect_payment":
    case "collect_payment_creem":
      if (text(d.payment_source) === "saved") return !has(d.payment_request_id) ? translate("a saved payment request") : null
      if (text(d.payment_amount_mode) === "variable") return !has(d.payment_amount_variable) ? translate("an amount variable") : null
      return !(Number(d.payment_amount) > 0) ? translate("an amount") : null
    case "voice_say":
      return !has(d.content_text) ? translate("the words to say") : null
    case "voice_play":
      return !rows<{ media_type?: string }>(d.media_items).some((m) => m.media_type === "audio") ? translate("an audio file") : null
    case "voice_menu":
      return !has(d.content_text) ? translate("the words to say before the options") : !menuOptions(d).length ? translate("at least one option") : null
    case "voice_digits":
      return !has(d.save_variable) ? translate("a variable to save the keys in") : null
    case "voice_speech":
      return !has(d.content_text) ? translate("the question") : !has(d.save_variable) ? translate("a variable to save the answer in") : null
    case "voice_bot":
      return !text(voiceSettings(d).voice_bot_id) ? translate("a voice bot") : null
    case "voice_transfer":
      return !isPhoneNumber(voiceSettings(d).number) ? translate("a phone number with its country code") : null
    default:
      return null
  }
}

export function formatDelay(s: number) {
  if (s >= 3600 && s % 3600 === 0) return translate(s === 3600 ? "{n} hour" : "{n} hours", { n: s / 3600 })
  if (s >= 60 && s % 60 === 0) return translate(s === 60 ? "{n} minute" : "{n} minutes", { n: s / 60 })
  return translate(s === 1 ? "{n} second" : "{n} seconds", { n: s })
}

export function summary(kind: BotNodeKind, d: Data): string {
  switch (kind) {
    case "start":
      return translate("Conversation starts")
    case "message": {
      const media = rows(d.media_items).length
      return text(d.content_text) || (media ? translate(media > 1 ? "{n} media files" : "{n} media file", { n: media }) : translate("No text yet"))
    }
    case "question":
      return text(d.content_text) || translate("No question yet")
    case "whatsapp_flow":
      return text(d.content_text) || translate("Pick a published Flow")
    case "condition":
      return rows<Condition>(d.conditions).length ? translate("Routes on the rules below") : translate("Add a rule")
    case "time_delay":
      return translate("Wait {time}", { time: formatDelay(Number(d.delay_seconds ?? 0)) })
    case "wait_reply":
      return translate("Wait up to {time}", { time: formatDelay(Number(d.wait_minutes ?? 0) * 60) })
    case "end_session":
      return text(d.content_text) || translate("Stops without a message")
    case "search_product":
      return text(d.search_source) === "variable" ? translate("Looks up {what}", { what: text(d.search_variable) || translate("a saved answer") }) : translate("Looks up the customer's last message")
    case "create_deal":
      return text(d.deal_value) ? translate("{title}, worth {value}", { title: text(d.deal_title) || translate("Deal with the customer"), value: text(d.deal_value) }) : text(d.deal_title) || translate("Deal with the customer")
    case "set_tags":
      return strings(d.tags).length ? translate("Tag {tags}", { tags: strings(d.tags).map((t) => `“${t}”`).join(", ") }) : translate("Choose tags")
    case "update_attribute":
      return (
        rows<{ attribute: string; value: string }>(d.attribute_updates)
          .filter((u) => text(u.attribute))
          .map((u) => `${u.attribute} = ${u.value ?? ""}`)
          .join(", ") || translate("Choose an attribute")
      )
    case "update_chat_status":
      return d.chat_status ? translate("Mark the chat {status}", { status: translate(text(d.chat_status).charAt(0).toUpperCase() + text(d.chat_status).slice(1)).toLowerCase() }) : translate("Choose a status")
    case "webhook":
      return text(d.webhook_url) ? `${text(d.webhook_method) || "POST"} ${text(d.webhook_url)}` : translate("Set a URL")
    case "google_sheet":
      return text(d.spreadsheet_id) ? translate("Append a row to {spreadsheet} › {sheet}", { spreadsheet: text(d.spreadsheet_name) || translate("the spreadsheet"), sheet: text(d.sheet_name) }) : translate("Choose a spreadsheet")
    case "notify_number":
      return text(d.notify_phone) ? translate("Alert {number}", { number: `+${text(d.notify_country_code)} ${text(d.notify_phone)}` }) : translate("Set a phone number")
    case "collect_payment":
    case "collect_payment_creem":
      if (text(d.payment_source) === "saved") return translate("Sends a saved payment request")
      if (text(d.payment_amount_mode) === "variable") return translate("Collect {amount}", { amount: text(d.payment_amount_variable) || translate("an amount") })
      return Number(d.payment_amount) > 0 ? translate("Collect {amount}", { amount: String(d.payment_amount) }) : translate("Set an amount")
    case "subscribe":
      return translate("Opts the contact in to campaigns")
    case "unsubscribe":
      return translate("Opts the contact out of campaigns")
    case "start-ai-agent":
      return translate("The AI agent takes over the chat")
    case "voice_say":
    case "voice_menu":
    case "voice_speech":
      return text(d.content_text) || translate("No words yet")
    case "voice_digits":
      return text(d.save_variable) ? translate("Saves up to {n} keys in {variable}", { n: voiceSettings(d).max_digits ?? 6, variable: text(d.save_variable) }) : translate("Choose a variable")
    case "voice_play": {
      const audio = rows<{ filename?: string; media_type?: string }>(d.media_items).find((m) => m.media_type === "audio")
      return audio ? translate("Plays {file}", { file: audio.filename ?? translate("the audio file") }) : translate("Upload an audio file")
    }
    case "voice_transfer":
      return isPhoneNumber(voiceSettings(d).number) ? translate("Calls {number}", { number: text(voiceSettings(d).number) }) : translate("Set a phone number")
    case "voice_record":
      return text(d.content_text) || translate("Records a message")
    case "voice_hangup":
      return text(d.content_text) || translate("Ends the call")
    case "voice_hours":
      return translate("Uses your business hours")
    default: {
      const missing = missingConfig(kind, d)
      return missing ? translate("Needs {what}", { what: missing }) : translate(NODE_SPECS[kind].description)
    }
  }
}

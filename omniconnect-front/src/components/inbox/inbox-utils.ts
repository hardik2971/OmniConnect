import type { Conversation, Message } from "@/types/models"
import { translate } from "@/lib/i18n"

export function contactName(c?: Conversation | null) {
  return c?.contact?.name || contactPhone(c) || translate("Unknown contact")
}

export function contactPhone(c?: Conversation | null) {
  const ct = c?.contact
  if (!ct) return ""
  if (ct.phone) return ct.phone
  return ct.contact_no ? `+${ct.country_code ?? ""}${ct.contact_no}`.replace("++", "+") : ""
}

export function previewText(m?: Pick<Message, "type" | "text"> | null): string {
  if (!m) return translate("No messages yet")
  if (m.text) return m.text
  const labels: Record<string, string> = {
    image: "Photo", video: "Video", audio: "Voice message", document: "Document", sticker: "Sticker",
    location: "Location", contact: "Contact card", template: "Template message", interactive: "Interactive message",
  }
  return translate(labels[m.type] ?? "Message")
}

export function dayLabel(iso: string) {
  const d = new Date(iso)
  const today = new Date()
  const y = new Date()
  y.setDate(today.getDate() - 1)
  if (d.toDateString() === today.toDateString()) return translate("Today")
  if (d.toDateString() === y.toDateString()) return translate("Yesterday")
  return d.toLocaleDateString("en-US", { weekday: "long", month: "short", day: "numeric" })
}

/** Customer-service window: free-form replies are allowed for 24h after the last inbound message. */
export function windowOpen(c?: Conversation | null) {
  if (!c) return false
  if (c.window_state) return c.window_state === "open"
  if (c.is_expired !== undefined) return !c.is_expired
  if (!c.last_inbound_at) return false
  return Date.now() - new Date(c.last_inbound_at).getTime() < 24 * 3600_000
}

export function mergeMessages(pages: Message[][], pending: Message[] = []): Message[] {
  const map = new Map<string, Message>()
  for (const page of pages) for (const m of page) map.set(m.id, m)
  for (const p of pending) {
    const dup = [...map.values()].some((m) => m.client_message_id && m.client_message_id === p.client_message_id)
    if (!dup) map.set(p.id, p)
  }
  return [...map.values()].sort((a, b) => new Date(a.created_at).getTime() - new Date(b.created_at).getTime())
}

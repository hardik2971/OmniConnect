import { http } from "@/lib/http"
import type { ListParams } from "@/types/api"
import type { ChannelConnection } from "@/api/channels.api"
import type { Message } from "@/types/models"

/** Fields of the email channel form (POST /channels with type "email", PATCH /channels/{id}). Ports may be numbers. */
export type EmailEncryption = "ssl" | "tls" | "none"
export type EmailSettings = {
  email?: string
  from_name?: string
  smtp_host?: string
  smtp_port?: number | string
  smtp_encryption?: EmailEncryption
  smtp_username?: string
  smtp_password?: string
  imap_host?: string
  imap_port?: number | string
  imap_encryption?: EmailEncryption
  imap_username?: string
  imap_password?: string
}

/** POST /channels/email/test: each server checked on its own. */
export interface EmailServerCheck {
  smtp: { ok: boolean; error: string | null }
  imap: { ok: boolean; error: string | null }
}

export const emailChannelApi = {
  test: (body: EmailSettings & { connection_id?: string }) => http.post<EmailServerCheck>("/channels/email/test", body),
  /** Reads the mailbox now. */
  sync: (id: string) => http.post<{ stored: number; connection: ChannelConnection }>(`/channels/${id}/email/sync`),
  /** The cleaned HTML of an email in a chat. */
  html: (messageId: string) => http.get<{ html: string; subject: string | null }>(`/email/messages/${messageId}/html`),
}

export type EmailBlock =
  | { type: "title"; text: string }
  | { type: "text"; text: string }
  | { type: "image"; url: string; alt?: string; link?: string }
  | { type: "button"; label: string; url: string }
  | { type: "divider" }
  | { type: "footer"; text: string }

export type EmailBlockType = EmailBlock["type"]

export interface EmailTemplate {
  id: string
  name: string
  subject: string
  category: "marketing" | "utility" | null
  /** Null in lists. */
  blocks: EmailBlock[] | null
  block_count: number
  created_at: string
  updated_at: string
}

export type EmailTemplateBody = { name: string; subject: string; category?: EmailTemplate["category"]; blocks: EmailBlock[] }

export interface RenderedEmail {
  subject: string
  html: string
  text: string
}

export const emailTemplatesApi = {
  list: (params?: ListParams) => http.list<EmailTemplate>("/email-templates", params),
  get: (id: string) => http.get<EmailTemplate>(`/email-templates/${id}`),
  create: (body: EmailTemplateBody) => http.post<EmailTemplate>("/email-templates", body),
  update: (id: string, body: Partial<EmailTemplateBody>) => http.patch<EmailTemplate>(`/email-templates/${id}`, body),
  remove: (id: string) => http.delete(`/email-templates/${id}`),
  mergeTags: () => http.get<{ tag: string; key: string; label: string }[]>("/email-templates/merge-tags"),
  preview: (body: { subject: string; blocks: EmailBlock[]; contact_id?: string }) => http.post<RenderedEmail>("/email-templates/preview", body),
  testSend: (id: string, body: { connection_id: string; to: string }) => http.post(`/email-templates/${id}/test-send`, body),
  /** Connected mailboxes a test email can go out from (template and broadcast managers can read it). */
  mailboxes: () => http.get<{ id: string; name: string; is_enabled: boolean }[]>("/email-templates/mailboxes"),
  /** Sends the template, filled in for the customer, into an email chat. */
  send: (id: string, conversationId: string) => http.post<Message>(`/email-templates/${id}/send`, { conversation_id: conversationId }),
}

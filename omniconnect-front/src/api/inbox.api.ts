import { http } from "@/lib/http"
import { crud } from "@/api/crud"
import type { ListParams } from "@/types/api"
import type { Channel } from "@/lib/channels"
import type { CannedResponse, Conversation, ConversationNote, InboxSummary, Message, UploadedMedia } from "@/types/models"

/** GET/POST /conversations/:id/ai-summary(/regenerate) */
export interface ConversationAiSummary {
  summary: string
  generated_at: string | null
  message_count?: number
  stale?: boolean
}

export interface ConversationListParams extends ListParams {
  folder?: "all" | "unassigned" | "assigned" | "mine"
  status?: string
  filter?: string
  tag?: string
  assignee_id?: string
  channel?: string
  /** `pagination.next_cursor` of the page before. */
  cursor?: string
}

export type SendMessageBody =
  | { type: "text"; text: string; reply_to_id?: string | null; client_message_id: string; /** Email chats: starts a new thread with this subject. */ subject?: string }
  | { type: "template"; template: { name: string; language: string; variables?: Record<string, unknown> }; client_message_id: string }
  | {
      type: "image" | "video" | "audio" | "document"
      /** id: a stored upload (e.g. a quick reply's file); url otherwise. */
      media: { id?: string; url: string; mime_type?: string; file_name?: string; caption?: string }
      client_message_id: string
      reply_to_id?: string | null
      /** Email chats: starts a new thread with this subject. */
      subject?: string
    }

export type StartConversationBody = (
  | { contact_id: string }
  | { contact_no: string; country_code?: string; name?: string }
  | { email: string; name?: string }
) & {
  /** Email channel: subject of the first email. */
  subject?: string
  template?: { name: string; language: string; variables?: Record<string, unknown> }
  /** Another channel than WhatsApp (a channel connection id). */
  connection_id?: string
  /** First message on that channel. */
  text?: string
}

/** GET /conversations/channels — where the signed-in member can start a chat. */
export interface StartChannel {
  key: string
  channel: Channel
  name: string
  connection_id: string | null
  /** any_number: SMS and WhatsApp; any_email: email; existing_contacts: only people who wrote to it first. */
  reach: "any_number" | "any_email" | "existing_contacts"
  can_start: boolean
  reason: string | null
}

export interface ReachableContact {
  id: string
  name: string
  phone: string | null
  email: string | null
  is_blocked: boolean
}

export const conversationsApi = {
  summary: () => http.get<InboxSummary>("/conversations/summary"),
  list: (params: ConversationListParams) => http.list<Conversation>("/conversations", params),
  get: (id: string) => http.get<Conversation>(`/conversations/${id}`),
  create: (contactId: string) => http.post<Conversation>("/conversations", { contact_id: contactId }),
  /**
   * New chat: opens (or reuses) the conversation for an existing contact or a new number, optionally sending an
   * approved template first (required outside the 24-hour window). New numbers become contacts.
   */
  start: (body: StartConversationBody) => http.post<Conversation & { message?: Message }>("/conversations", body),
  startChannels: () => http.get<StartChannel[]>("/conversations/channels"),
  /** Contacts who wrote to a connection before (Telegram, Messenger and Instagram can only reach them). */
  channelContacts: (connectionId: string, search?: string) =>
    http.get<ReachableContact[]>("/conversations/channel-contacts", { connection_id: connectionId, search: search || undefined }),
  update: (id: string, body: Partial<Pick<Conversation, "status" | "is_favorite" | "is_bot_active" | "ai_agent_active" | "ai_chatbot_id">>) =>
    http.patch<Conversation>(`/conversations/${id}`, body),
  /** Owners and administrators only. The row comes back empty if the customer writes again. */
  remove: (id: string) => http.delete(`/conversations/${id}`),
  read: (id: string, upToMessageId?: string) => http.post(`/conversations/${id}/read`, { up_to_message_id: upToMessageId }),
  unread: (id: string) => http.post(`/conversations/${id}/unread`),
  setTags: (id: string, tags: string[]) => http.post<Conversation>(`/conversations/${id}/tags`, { tags }),
  removeTag: (id: string, tag: string) => http.delete<Conversation>(`/conversations/${id}/tags/${encodeURIComponent(tag)}`),
  assign: (id: string, body: { assignee_id: string | null; team_id?: string | null; note?: string }) =>
    http.post<Conversation>(`/conversations/${id}/assign`, body),
  pin: (id: string) => http.post(`/conversations/${id}/pin`),
  unpin: (id: string) => http.post(`/conversations/${id}/unpin`),
  block: (id: string) => http.post(`/conversations/${id}/block`),
  unblock: (id: string) => http.post(`/conversations/${id}/unblock`),
  call: (id: string) => http.post(`/conversations/${id}/call`),
  typing: (id: string) => http.post(`/conversations/${id}/typing`),
  /** A WhatsApp product card when the product is in the connected catalog, otherwise its picture and details. */
  sendProduct: (id: string, body: { product_id: string; note?: string }) => http.post<Message>(`/conversations/${id}/send-product`, body),
  /** A published WhatsApp Flow, as a button that opens the form. */
  sendForm: (id: string, body: { whatsapp_flow_id: string; body: string; button_text?: string }) => http.post<Message>(`/conversations/${id}/send-form`, body),
  /** A promo code; on WhatsApp it is also kept for the customer's next order. */
  sendDiscount: (id: string, body: { discount_code_id: string; note?: string }) => http.post<Message>(`/conversations/${id}/send-discount`, body),
  /** The whole WhatsApp catalog, or the chosen products. */
  sendCatalog: (id: string, body: { body: string; footer?: string; header?: string; product_ids?: string[] }) => http.post<Message>(`/conversations/${id}/send-catalog`, body),
  transcript: (id: string) => http.blob(`/conversations/${id}/transcript`),
  aiSummary: (id: string) => http.get<ConversationAiSummary>(`/conversations/${id}/ai-summary`),
  regenerateAiSummary: (id: string) => http.post<ConversationAiSummary>(`/conversations/${id}/ai-summary/regenerate`),
}

/** Messages are nested under their conversation (`/conversations/:id/messages`). */
export const messagesApi = {
  list: (conversationId: string, params?: { before?: string; per_page?: number; page?: number }) =>
    http.list<Message>(`/conversations/${conversationId}/messages`, params),
  pins: (conversationId: string) => http.get<Message[]>(`/conversations/${conversationId}/messages/pins`),
  send: (conversationId: string, body: SendMessageBody) => http.post<Message>(`/conversations/${conversationId}/messages`, body),
  batch: (conversationId: string, messages: SendMessageBody[]) =>
    http.post<Message[]>(`/conversations/${conversationId}/messages/batch`, { messages }),
  retry: (conversationId: string, messageId: string) => http.post<Message>(`/conversations/${conversationId}/messages/${messageId}/retry`),
  react: (conversationId: string, messageId: string, emoji: string) =>
    http.post<Message>(`/conversations/${conversationId}/messages/${messageId}/react`, { emoji }),
  pin: (conversationId: string, messageId: string, duration: "24h" | "7d" | "30d" = "7d") =>
    http.post(`/conversations/${conversationId}/messages/${messageId}/pin`, { duration }),
  unpin: (conversationId: string, messageId: string) => http.post(`/conversations/${conversationId}/messages/${messageId}/unpin`),
  media: (conversationId: string, messageId: string) => http.blob(`/conversations/${conversationId}/messages/${messageId}/media`),
}

export const conversationNotesApi = {
  ...crud<ConversationNote, { conversation_id: string; body: string }, { body: string }>("/conversation-notes"),
  forConversation: (conversationId: string) => http.list<ConversationNote>("/conversation-notes", { conversation_id: conversationId }),
}

export const conversationTagsApi = crud<{ id: string; name: string; color?: string }>("/conversation-tags")

export const cannedResponsesApi = {
  ...crud<CannedResponse>("/canned-responses"),
  /** Counts a use, so the most used replies are listed first. */
  used: (id: string) => http.post(`/canned-responses/${id}/used`),
}

export const uploadsApi = {
  upload: (file: File, folder?: string) => {
    const form = new FormData()
    form.append("file", file)
    if (folder) form.append("folder", folder)
    return http.upload<{ url: string; mime_type?: string; file_name?: string; size?: number; id?: string; media_type?: UploadedMedia["media_type"] }>("/uploads", form)
  },
  batch: (files: File[]) => {
    const form = new FormData()
    files.forEach((f) => form.append("files[]", f))
    return http.upload<{ url: string; file_name?: string }[]>("/uploads/batch", form)
  },
}

export const teamInboxSettingsApi = {
  get: () => http.get<Record<string, unknown>>("/team-inbox-settings"),
  update: (body: Record<string, unknown>) => http.patch("/team-inbox-settings", body),
}

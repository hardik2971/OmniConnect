import { http } from "@/lib/http"

export type CopilotActionStatus = "proposed" | "running" | "confirmed" | "cancelled" | "failed" | "expired"

/** A change the assistant suggests. Nothing happens until the person confirms it. */
export interface CopilotAction {
  id: string
  type: string
  status: CopilotActionStatus
  /** What will happen, e.g. "Close 3 chats". */
  title: string
  /** Lines under the title: the chats, contacts or settings it touches. */
  details: string[]
  /** Shown before confirming when the change has effects beyond the app (automatic replies, ad spend). */
  warning: string | null
  result: string | null
  error: string | null
  expires_at: string | null
  decided_at: string | null
}

export interface CopilotMessage {
  id: string
  role: "user" | "assistant"
  content: string
  /** Pages the answer points to. */
  links: { label: string; href: string }[]
  /** A chatbot the assistant suggests; nothing exists until the person creates it. */
  chatbot: { goal: string } | null
  /** Changes suggested in this answer. */
  actions: CopilotAction[]
  created_at: string | null
}

export interface CopilotThread {
  id: string
  title: string
  last_message_at: string | null
}

export type CopilotChat = CopilotThread & { messages: CopilotMessage[] }

/** The signed-in person's own chats with the assistant. */
export const copilotApi = {
  threads: () => http.get<CopilotThread[]>("/copilot/threads"),
  thread: (id: string) => http.get<CopilotChat>(`/copilot/threads/${id}`),
  remove: (id: string) => http.delete(`/copilot/threads/${id}`),
  /** Answers with the whole chat. Without `thread_id` a new one starts. */
  ask: (body: { message: string; thread_id?: string }) => http.post<CopilotChat>("/copilot/messages", body),
  /** Carries out a suggested change (only once, however often it is pressed). */
  confirmAction: (id: string) => http.post<CopilotAction>(`/copilot/actions/${id}/confirm`),
  cancelAction: (id: string) => http.post<CopilotAction>(`/copilot/actions/${id}/cancel`),
}

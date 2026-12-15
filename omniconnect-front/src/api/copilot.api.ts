import { http } from "@/lib/http"

export interface CopilotMessage {
  id: string
  role: "user" | "assistant"
  content: string
  /** Pages the answer points to. */
  links: { label: string; href: string }[]
  /** A chatbot the assistant suggests; nothing exists until the person creates it. */
  chatbot: { goal: string } | null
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
}

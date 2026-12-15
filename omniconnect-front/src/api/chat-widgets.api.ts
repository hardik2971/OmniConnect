import { crud } from "@/api/crud"
import type { ChatWidget } from "@/types/chat-widget"

export type ChatWidgetBody = Pick<ChatWidget, "name" | "is_active" | "allowed_domains" | "settings">

export const chatWidgetsApi = crud<ChatWidget, ChatWidgetBody, Partial<ChatWidgetBody>>("/chat-widgets")

/** One AI agent (GET /ai/chatbots). */
export interface AiBot {
  id: string
  name: string
  description?: string | null
  instructions?: string | null
  /** 0 = always the same wording, 1 = most varied. */
  temperature: number
  /** null = reads every knowledge base. */
  knowledge_base_id?: string | null
  knowledge_base_name?: string | null
  store_data_enabled: boolean
  is_active: boolean
  is_default: boolean
  replies_count: number
  /** Where it is chosen by name: rules, chatbots with an AI agent step, phone agents. */
  used_in?: { rules: number; flows: number; voice_bots: number }
  last_used_at?: string | null
  created_at: string
}

export interface AiBotLog {
  id: string
  status: "replied" | "handed_off" | "limit_reached" | "no_knowledge" | "failed"
  question?: string | null
  answer?: string | null
  error?: string | null
  sources: string[]
  model?: string | null
  duration_ms?: number | null
  input_tokens?: number | null
  output_tokens?: number | null
  conversation_id?: string | null
  contact_name?: string | null
  created_at: string
}

export interface KnowledgeSource {
  id: string
  type: "file" | "url" | "google_sheet"
  name: string
  location: string
  sheet_name?: string | null
  status: "pending" | "indexed" | "failed"
  error?: string | null
  chunks_count: number
  is_active: boolean
  indexed_at?: string | null
  created_at: string
}

export interface KnowledgeChunk {
  id: string
  position: number
  content: string
}

export interface KnowledgeMatch {
  id: string
  kind: "entry" | "source"
  title: string
  content: string
  score: number
}

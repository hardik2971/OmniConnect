export type AskField = "off" | "optional" | "required"

export interface ChatWidgetSettings {
  avatar_url: string | null
  icon_url: string | null
  shape: "circle" | "rounded" | "square" | "pill"
  position: "right" | "left"
  button_text: string | null
  accent_color: string
  title: string | null
  subtitle: string | null
  ask_name: AskField
  ask_email: AskField
  ask_phone: AskField
  allow_files: boolean
}

export interface ChatWidget {
  id: string
  name: string
  public_key: string
  is_active: boolean
  allowed_domains: string[]
  settings: ChatWidgetSettings
  embed_code: string
  chats_count: number
  created_at: string
}

import { Camera, Globe, Mail, MessageCircle, MessageSquareText, MessagesSquare, Send, type LucideIcon } from "lucide-react"

/** The channels a chat can come from, with the word used in the API. */
export const CHANNELS = {
  whatsapp: { label: "WhatsApp", icon: MessageCircle },
  webchat: { label: "Website chat", icon: Globe },
  telegram: { label: "Telegram", icon: Send },
  sms: { label: "SMS", icon: MessageSquareText },
  messenger: { label: "Messenger", icon: MessagesSquare },
  instagram: { label: "Instagram", icon: Camera },
  email: { label: "Email", icon: Mail },
} satisfies Record<string, { label: string; icon: LucideIcon }>

export type Channel = keyof typeof CHANNELS

/** Chats without a channel come from before there was more than one. */
export const channelOf = (c: { channel?: Channel | null }): Channel => (c.channel && c.channel in CHANNELS ? c.channel : "whatsapp")

/** The channels a workspace can connect. Shown on the home page and in the omnichannel visuals. */
export type Channel = {
  key: string;
  name: string;
  /** What the channel is used for, in a few words. */
  note: string;
  /** Brand-adjacent tint for the channel dot and monogram. */
  color: string;
  /** Short label used inside small UI mock-ups. */
  short: string;
};

export const channels: Channel[] = [
  { key: "whatsapp", name: "WhatsApp", short: "WhatsApp", note: "Official Cloud API, chats and calls", color: "#25d366" },
  { key: "instagram", name: "Instagram", short: "Instagram", note: "DMs and comment replies", color: "#d62976" },
  { key: "messenger", name: "Messenger", short: "Messenger", note: "Your Facebook Page inbox", color: "#0866ff" },
  { key: "telegram", name: "Telegram", short: "Telegram", note: "Chats with your Telegram bot", color: "#229ed9" },
  { key: "sms", name: "SMS", short: "SMS", note: "On your Twilio or Exotel number", color: "#f22f46" },
  { key: "email", name: "Email", short: "Email", note: "Any mailbox over IMAP and SMTP", color: "#7c5cff" },
  { key: "webchat", name: "Website chat", short: "Web chat", note: "A chat button on your site", color: "#0b8a68" },
  { key: "voice", name: "Phone", short: "Phone", note: "Twilio or Exotel lines, IVR and voice bots", color: "#d97706" },
];

export const getChannel = (key: string) => channels.find((c) => c.key === key)!;

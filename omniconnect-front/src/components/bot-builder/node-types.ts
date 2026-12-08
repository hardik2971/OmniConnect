import {
  Bot, Clock, FileText, Flag, GitBranch, Globe, HelpCircle, Image as ImageIcon, List, MessageSquareText,
  MousePointerClick, PlayCircle, Tag, UserRoundCheck, type LucideIcon,
} from "lucide-react"

export type BotNodeKind =
  | "start" | "message" | "buttons" | "list" | "question" | "media" | "template"
  | "condition" | "delay" | "assign" | "tag" | "webhook" | "ai" | "end"

export interface NodeSpec {
  kind: BotNodeKind
  label: string
  description: string
  icon: LucideIcon
  group: "Send" | "Ask" | "Logic" | "Act"
  tone: "primary" | "accent" | "info" | "warning" | "danger" | "neutral"
  defaults: Record<string, unknown>
}

export const NODE_SPECS: Record<BotNodeKind, NodeSpec> = {
  start: { kind: "start", label: "Start", description: "Where every conversation enters", icon: PlayCircle, group: "Logic", tone: "primary", defaults: {} },
  message: { kind: "message", label: "Message", description: "Send a text message", icon: MessageSquareText, group: "Send", tone: "primary", defaults: { text: "" } },
  media: { kind: "media", label: "Media", description: "Send an image, video or file", icon: ImageIcon, group: "Send", tone: "primary", defaults: { media_type: "image", url: "", caption: "" } },
  template: { kind: "template", label: "Template", description: "Send an approved template", icon: FileText, group: "Send", tone: "primary", defaults: { template_name: "", language: "en" } },
  buttons: { kind: "buttons", label: "Buttons", description: "Up to 3 reply buttons", icon: MousePointerClick, group: "Ask", tone: "accent", defaults: { text: "", buttons: ["Yes", "No"] } },
  list: { kind: "list", label: "List", description: "A menu of up to 10 options", icon: List, group: "Ask", tone: "accent", defaults: { text: "", button_label: "View options", items: ["Option 1", "Option 2"] } },
  question: { kind: "question", label: "Question", description: "Ask and save the answer", icon: HelpCircle, group: "Ask", tone: "accent", defaults: { text: "", save_to: "", validation: "text" } },
  condition: { kind: "condition", label: "Condition", description: "Branch on a value", icon: GitBranch, group: "Logic", tone: "warning", defaults: { field: "message", operator: "contains", value: "" } },
  delay: { kind: "delay", label: "Delay", description: "Wait before continuing", icon: Clock, group: "Logic", tone: "warning", defaults: { seconds: 5 } },
  assign: { kind: "assign", label: "Hand over", description: "Assign to an agent or team", icon: UserRoundCheck, group: "Act", tone: "info", defaults: { assignee_id: "", team_id: "" } },
  tag: { kind: "tag", label: "Add tag", description: "Tag the contact", icon: Tag, group: "Act", tone: "info", defaults: { tag: "" } },
  webhook: { kind: "webhook", label: "Webhook", description: "Call your API", icon: Globe, group: "Act", tone: "info", defaults: { method: "POST", url: "", body: "" } },
  ai: { kind: "ai", label: "AI agent", description: "Let the AI agent answer", icon: Bot, group: "Act", tone: "accent", defaults: { instructions: "" } },
  end: { kind: "end", label: "End", description: "Close the bot session", icon: Flag, group: "Logic", tone: "danger", defaults: {} },
}

export const PALETTE_GROUPS: NodeSpec["group"][] = ["Send", "Ask", "Logic", "Act"]

/** Output handles per node: buttons/list get one per option, condition gets yes/no. */
export function outputsFor(kind: BotNodeKind, data: Record<string, unknown>): { id: string; label?: string }[] {
  if (kind === "end") return []
  if (kind === "buttons") return ((data.buttons as string[]) ?? []).map((b, i) => ({ id: `btn-${i}`, label: b || `Button ${i + 1}` }))
  if (kind === "list") return ((data.items as string[]) ?? []).map((b, i) => ({ id: `item-${i}`, label: b || `Option ${i + 1}` }))
  if (kind === "condition") return [{ id: "yes", label: "Yes" }, { id: "no", label: "No" }]
  if (kind === "webhook") return [{ id: "success", label: "Success" }, { id: "failure", label: "Failed" }]
  return [{ id: "next" }]
}

export function summary(kind: BotNodeKind, d: Record<string, unknown>): string {
  switch (kind) {
    case "start":
      return "Conversation starts"
    case "message":
    case "buttons":
    case "list":
    case "question":
      return (d.text as string) || "No text yet"
    case "media":
      return (d.caption as string) || (d.url as string) || "No file yet"
    case "template":
      return (d.template_name as string) || "Pick a template"
    case "condition":
      return d.value ? `If ${d.field} ${d.operator} “${d.value}”` : "Set a condition"
    case "delay":
      return `Wait ${d.seconds ?? 0} seconds`
    case "assign":
      return d.assignee_id || d.team_id ? "Hands over to your team" : "Choose who takes over"
    case "tag":
      return (d.tag as string) ? `Tag “${d.tag}”` : "Choose a tag"
    case "webhook":
      return (d.url as string) ? `${d.method} ${d.url}` : "Set a URL"
    case "ai":
      return "AI agent replies from your knowledge base"
    case "end":
      return "Bot stops here"
  }
}

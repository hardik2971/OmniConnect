import { humanize } from "@/lib/utils"

const duration = (s: number) => (s >= 60 ? `${Math.floor(s / 60)} min ${s % 60} s` : `${s} s`)

/** Turns the API's `[kind:{json}]` timeline lines into a sentence; any other text is returned as it is. */
export function activityText(text: string | null): string {
  const match = /^\[([a-z_]+):(\{[\s\S]*\})\]$/.exec(text ?? "")
  if (!match) return text ?? ""
  let d: Record<string, unknown>
  try {
    d = JSON.parse(match[2])
  } catch {
    return text ?? ""
  }
  const s = (key: string) => (typeof d[key] === "string" ? (d[key] as string) : "")
  const by = s("by") && s("by") !== "system" ? ` by ${s("by")}` : ""
  switch (match[1]) {
    case "init":
      return s("by") ? `${s("by")} started this chat` : "Chat started"
    case "assign":
      if (!s("to") || s("to") === "Unassigned") return `Unassigned${by}`
      return s("to") === s("by") ? `Assigned to ${s("to")}` : `Assigned to ${s("to")}${by}`
    case "status":
      return s("from") ? `Marked ${humanize(s("to")).toLowerCase()}${by}` : `Chat is ${humanize(s("to")).toLowerCase()}`
    case "call": {
      const length = Number(d.duration) || 0
      return `${s("direction") === "inbound" ? "Incoming" : "Outgoing"} call, ${length ? duration(length) : humanize(s("status")).toLowerCase() || "ended"}`
    }
    case "bot":
      if (s("event") === "notify_failed") return `${s("bot") || "The chatbot"} couldn't notify ${s("to") || "the team"}`
      return `${s("bot") || "Chatbot"} ${s("event") === "ended" ? "finished" : humanize(s("event") || "started").toLowerCase()}`
    default:
      return humanize(match[1])
  }
}

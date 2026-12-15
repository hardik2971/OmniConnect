type Question = { label: string; options: Record<string, string> }

/** Questions of a form by component name, read from its Flow JSON. */
export function flowQuestions(json: unknown): Record<string, Question> {
  const out: Record<string, Question> = {}
  const walk = (node: unknown) => {
    if (Array.isArray(node)) return node.forEach(walk)
    if (!node || typeof node !== "object") return
    const n = node as Record<string, unknown>
    if (typeof n.name === "string" && typeof n.label === "string") {
      const options: Record<string, string> = {}
      if (Array.isArray(n["data-source"]))
        for (const o of n["data-source"] as { id?: unknown; title?: unknown }[]) if (typeof o?.id === "string" && typeof o.title === "string") options[o.id] = o.title
      out[n.name] = { label: n.label, options }
    }
    Object.values(n).forEach(walk)
  }
  walk(json)
  return out
}

/** One answer as text: option titles instead of ids, lists joined, yes/no for checkboxes. */
export function answerText(value: unknown, question?: Question): string {
  if (Array.isArray(value)) return value.map((v) => answerText(v, question)).join(", ")
  if (typeof value === "boolean") return value ? "Yes" : "No"
  if (value === null || value === undefined || value === "") return "—"
  if (typeof value === "object") return JSON.stringify(value)
  return question?.options[String(value)] ?? String(value)
}

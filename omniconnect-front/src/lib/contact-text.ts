/** Mirrors the API's `App\Support\ContactText`: `{Hi|Hello}` wordings and `{{contact.*}}` fields. */

const GROUP = /(?<!\{)\{((?:\{\{[^{}]*\}\}|[^{}])*)\}(?!\})/gu
const TOKEN = /\{\{\s*contact\.([a-zA-Z0-9_.\- ]+?)\s*\}\}/g
const FIELDS = ["name", "first_name", "phone", "email"]

const SAMPLE: Record<string, string> = { name: "Asha Rao", first_name: "Asha", phone: "15550102030", email: "asha@example.com" }

/** One example of the text; a different `n` picks other wordings. */
export function vary(text: string, n: number): string {
  let i = 0
  return text.replace(GROUP, (all, inner: string) => {
    if (!inner.includes("|")) return all
    const options = inner.split("|")
    return options[(n + i++) % options.length]
  })
}

/** How many different texts the wordings can make. */
export function wordings(text: string): number {
  let n = 1
  for (const m of text.matchAll(GROUP)) if (m[1].includes("|")) n *= m[1].split("|").length
  return n
}

export const fillSample = (text: string) => text.replace(TOKEN, (_, f: string) => SAMPLE[f] ?? `[${f.replace(/^attributes\./, "")}]`)

/** Why the API would refuse this text, or null. */
export function contactTextProblem(text: string): string | null {
  for (const m of text.matchAll(/\{\{([^{}]*)\}\}/g)) {
    const field = /^\s*contact\.(.+?)\s*$/.exec(m[1])?.[1] ?? ""
    if (!FIELDS.includes(field) && !/^attributes\.[a-zA-Z0-9_.\- ]+$/.test(field)) return `There is no contact field called {{${m[1].trim()}}}.`
  }
  const rest = text.replace(/\{\{[^{}]*\}\}/g, "").replace(/\{[^{}]*\}/g, "")
  return /[{}]/.test(rest) ? "A { or } has no partner. Write wordings to choose from like {Hi|Hello}." : null
}

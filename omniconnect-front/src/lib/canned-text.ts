/** Placeholders a canned response may use. The API fills the same ones for automatic replies. */
export const CANNED_VARIABLES = ["name", "first_name", "phone", "email", "business_name"] as const

export type CannedVariable = (typeof CANNED_VARIABLES)[number]

/** Fills {{name}}, {{first_name}}, {{phone}}, {{email}} and {{business_name}}; other {{…}} stay as written. */
export function fillCannedText(body: string, values: Partial<Record<CannedVariable, string | null | undefined>>): string {
  const name = (values.name ?? "").trim()
  const all: Record<string, string> = {
    name,
    first_name: values.first_name ?? name.split(/\s+/)[0] ?? "",
    phone: values.phone ?? "",
    email: values.email ?? "",
    business_name: values.business_name ?? "",
  }
  return body.replace(/\{\{\s*([a-z_]+)\s*\}\}/gi, (whole, key: string) => all[key.toLowerCase()] ?? whole)
}

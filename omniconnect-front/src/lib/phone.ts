import type { Contact } from "@/types/models"

export function contactPhone(c: Pick<Contact, "phone" | "country_code" | "contact_no">): string {
  if (c.phone) return c.phone
  if (!c.contact_no) return ""
  return `+${(c.country_code ?? "").replace(/^\+/, "")} ${c.contact_no}`.trim()
}

/** Split "+91 98765 43210" into { country_code: "91", contact_no: "9876543210" } using a leading + or a default code. */
export function splitPhone(raw: string, defaultCode = ""): { country_code: string; contact_no: string } {
  const digits = raw.replace(/[^\d+]/g, "")
  if (digits.startsWith("+")) {
    const d = digits.slice(1)
    const ccLen = d.length > 10 ? d.length - 10 : 1
    return { country_code: d.slice(0, ccLen), contact_no: d.slice(ccLen) }
  }
  return { country_code: defaultCode.replace(/^\+/, ""), contact_no: digits }
}

export function attributesToList(a: Contact["attributes"]): { key: string; value: string }[] {
  if (!a) return []
  if (Array.isArray(a)) return a
  return Object.entries(a).map(([key, value]) => ({ key, value: String(value) }))
}

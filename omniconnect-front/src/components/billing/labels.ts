import { humanize } from "@/lib/utils"

/** "annual" → "Yearly", "monthly" → "Monthly". */
export const cycleLabel = (c: string | null | undefined) => (c === "annual" ? "Yearly" : c === "monthly" ? "Monthly" : humanize(c ?? ""))

/** "pro" → "Pro". */
export const planTitle = (name: string | null | undefined) => humanize(name || "plan")

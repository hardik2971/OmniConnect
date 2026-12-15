/** Wall-clock dates and times in a named timezone. Dates are "YYYY-MM-DD" strings, times "HH:mm". */

const partsFormat = new Map<string, Intl.DateTimeFormat>()

function parts(at: Date, zone: string): Record<string, string> {
  let f = partsFormat.get(zone)
  if (!f) {
    f = new Intl.DateTimeFormat("en-CA", {
      timeZone: zone, hourCycle: "h23", year: "numeric", month: "2-digit", day: "2-digit", hour: "2-digit", minute: "2-digit", second: "2-digit",
    })
    partsFormat.set(zone, f)
  }
  return Object.fromEntries(f.formatToParts(at).map((p) => [p.type, p.value]))
}

export function dateIn(at: string | Date, zone: string): string {
  const p = parts(new Date(at), zone)
  return `${p.year}-${p.month}-${p.day}`
}

export function timeIn(at: string | Date, zone: string): string {
  const p = parts(new Date(at), zone)
  return `${p.hour}:${p.minute}`
}

/** "2026-12-14" + "09:30" in `zone` → UTC ISO string. */
export function toUtc(date: string, time: string, zone: string): string {
  const wall = Date.parse(`${date}T${time}:00Z`)
  const offset = (ms: number) => {
    const p = parts(new Date(ms), zone)
    return Date.parse(`${p.year}-${p.month}-${p.day}T${p.hour}:${p.minute}:${p.second}Z`) - ms
  }
  // Second pass: the offset at the result can differ from the first guess around a clock change.
  const guess = wall - offset(wall)
  return new Date(wall - offset(guess)).toISOString()
}

export function addDays(date: string, days: number): string {
  const d = new Date(`${date}T00:00:00Z`)
  d.setUTCDate(d.getUTCDate() + days)
  return d.toISOString().slice(0, 10)
}

export function addMonths(date: string, months: number): string {
  const [y, m] = date.split("-").map(Number)
  return new Date(Date.UTC(y, m - 1 + months, 1)).toISOString().slice(0, 10)
}

/** Monday of the week `date` falls in. */
export function startOfWeek(date: string): string {
  return addDays(date, -((new Date(`${date}T00:00:00Z`).getUTCDay() + 6) % 7))
}

/** The whole weeks (Monday first) that cover the month of `date`. */
export function monthGrid(date: string): string[] {
  const first = `${date.slice(0, 7)}-01`
  const last = addDays(addMonths(first, 1), -1)
  const start = startOfWeek(first)
  const weeks = Math.ceil((Date.parse(last) - Date.parse(start) + 86400_000) / (7 * 86400_000))
  return Array.from({ length: weeks * 7 }, (_, i) => addDays(start, i))
}

/** Formats a calendar date without shifting it to the viewer's timezone. */
export function formatDay(date: string, options: Intl.DateTimeFormatOptions): string {
  return new Date(`${date}T00:00:00Z`).toLocaleDateString("en-US", { ...options, timeZone: "UTC" })
}

export function formatTimeIn(at: string, zone: string): string {
  return new Date(at).toLocaleTimeString("en-US", { hour: "numeric", minute: "2-digit", timeZone: zone })
}

/**
 * Minimal .xlsx reader for the contact import: returns the first worksheet as rows of strings.
 * Uses only browser built-ins (ZIP parsing by hand, `DecompressionStream("deflate-raw")`, `DOMParser`),
 * so no spreadsheet library is shipped. Formulas are read as their cached values; dates stay as serials.
 */

interface ZipEntry {
  method: number
  size: number
  offset: number
}

function readZipDirectory(buf: Uint8Array): Map<string, ZipEntry> {
  const view = new DataView(buf.buffer, buf.byteOffset, buf.byteLength)
  let eocd = -1
  for (let i = buf.length - 22; i >= Math.max(0, buf.length - 65_557); i--) {
    if (view.getUint32(i, true) === 0x06054b50) {
      eocd = i
      break
    }
  }
  if (eocd < 0) throw new Error("This file isn't a valid .xlsx workbook.")
  const count = view.getUint16(eocd + 10, true)
  let p = view.getUint32(eocd + 16, true)
  const entries = new Map<string, ZipEntry>()
  const decoder = new TextDecoder()
  for (let i = 0; i < count; i++) {
    if (view.getUint32(p, true) !== 0x02014b50) break
    const method = view.getUint16(p + 10, true)
    const size = view.getUint32(p + 20, true)
    const nameLen = view.getUint16(p + 28, true)
    const extraLen = view.getUint16(p + 30, true)
    const commentLen = view.getUint16(p + 32, true)
    const offset = view.getUint32(p + 42, true)
    const name = decoder.decode(buf.subarray(p + 46, p + 46 + nameLen))
    entries.set(name, { method, size, offset })
    p += 46 + nameLen + extraLen + commentLen
  }
  return entries
}

async function readEntry(buf: Uint8Array, entry: ZipEntry): Promise<string> {
  const view = new DataView(buf.buffer, buf.byteOffset, buf.byteLength)
  const start = entry.offset + 30 + view.getUint16(entry.offset + 26, true) + view.getUint16(entry.offset + 28, true)
  const data = buf.slice(start, start + entry.size)
  if (entry.method === 0) return new TextDecoder().decode(data)
  if (entry.method !== 8) throw new Error("This workbook uses an unsupported compression. Save it again from Excel or export a CSV.")
  if (typeof DecompressionStream === "undefined") throw new Error("Your browser can't read .xlsx files. Export the sheet as CSV instead.")
  const stream = new Blob([data]).stream().pipeThrough(new DecompressionStream("deflate-raw"))
  return new Response(stream).text()
}

const xml = (text: string) => new DOMParser().parseFromString(text, "application/xml")
const all = (node: Document | Element, tag: string) => Array.from(node.getElementsByTagNameNS("*", tag))

/** "BC12" → 54 (0-based column index). */
function columnIndex(ref: string): number {
  let n = 0
  for (const ch of ref.replace(/\d+$/, "")) n = n * 26 + (ch.toUpperCase().charCodeAt(0) - 64)
  return n - 1
}

function numericText(v: string): string {
  const n = Number(v)
  // Phone numbers stored as numbers often come back in exponent form (9.1987654321E11).
  return Number.isFinite(n) && Number.isInteger(n) && /e/i.test(v) ? n.toFixed(0) : v
}

export async function parseXlsx(file: Blob): Promise<string[][]> {
  const buf = new Uint8Array(await file.arrayBuffer())
  const zip = readZipDirectory(buf)
  const get = async (name: string) => {
    const e = zip.get(name)
    return e ? readEntry(buf, e) : null
  }

  // First sheet in workbook order, resolved through the workbook relationships.
  let sheetPath = "xl/worksheets/sheet1.xml"
  const workbook = await get("xl/workbook.xml")
  const rels = await get("xl/_rels/workbook.xml.rels")
  if (workbook && rels) {
    const first = all(xml(workbook), "sheet")[0]
    const rid = first?.getAttribute("r:id") ?? first?.getAttributeNS("http://schemas.openxmlformats.org/officeDocument/2006/relationships", "id")
    const target = all(xml(rels), "Relationship").find((r) => r.getAttribute("Id") === rid)?.getAttribute("Target")
    if (target) sheetPath = target.startsWith("/") ? target.slice(1) : `xl/${target.replace(/^\.\//, "")}`
  }
  const sheet = await get(sheetPath)
  if (!sheet) throw new Error("Couldn't find a worksheet in this workbook.")

  const sharedText = await get("xl/sharedStrings.xml")
  const shared = sharedText ? all(xml(sharedText), "si").map((si) => all(si, "t").map((t) => t.textContent ?? "").join("")) : []

  const rows: string[][] = []
  for (const row of all(xml(sheet), "row")) {
    const out: string[] = []
    for (const c of all(row, "c")) {
      const ref = c.getAttribute("r")
      const col = ref ? columnIndex(ref) : out.length
      const type = c.getAttribute("t")
      const v = all(c, "v")[0]?.textContent ?? ""
      let value: string
      if (type === "s") value = shared[Number(v)] ?? ""
      else if (type === "inlineStr") value = all(c, "t").map((t) => t.textContent ?? "").join("")
      else if (type === "b") value = v === "1" ? "TRUE" : "FALSE"
      else if (type === "str" || type === "e") value = v
      else value = numericText(v)
      while (out.length < col) out.push("")
      out[col] = value
    }
    rows.push(out)
  }
  // Drop trailing blank rows (Excel keeps formatted empty rows).
  while (rows.length && rows[rows.length - 1].every((x) => !x.trim())) rows.pop()
  return rows
}

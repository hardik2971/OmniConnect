/**
 * Voice notes must reach WhatsApp as Ogg/Opus or MP4/AAC. Firefox records Ogg and Safari MP4; Chrome records the same
 * Opus sound inside WebM, so here it is moved into an Ogg file. The sound itself isn't re-encoded.
 */

const TYPES = ["audio/ogg;codecs=opus", "audio/webm;codecs=opus", "audio/mp4"]

export function recordingType(): string | null {
  if (typeof MediaRecorder === "undefined" || !navigator.mediaDevices?.getUserMedia) return null
  return TYPES.find((t) => MediaRecorder.isTypeSupported(t)) ?? null
}

export async function toVoiceFile(recording: Blob): Promise<File> {
  const name = `voice-note-${new Date().toISOString().slice(0, 19).replace(/[:T]/g, "-")}`
  if (recording.type.includes("webm")) {
    const ogg = webmToOgg(new Uint8Array(await recording.arrayBuffer()))
    return new File([ogg], `${name}.ogg`, { type: "audio/ogg" })
  }
  return recording.type.includes("mp4") ? new File([recording], `${name}.m4a`, { type: "audio/mp4" }) : new File([recording], `${name}.ogg`, { type: "audio/ogg" })
}

// ── WebM (EBML) reading ──────────────────────────────────────────────────────

/** Elements that only hold other elements: their content is read like the level above. */
const CONTAINERS = new Set([0x18538067 /* Segment */, 0x1f43b675 /* Cluster */, 0x1654ae6b /* Tracks */, 0xae /* TrackEntry */, 0xa0 /* BlockGroup */])
const CODEC_PRIVATE = 0x63a2
const SIMPLE_BLOCK = 0xa3
const BLOCK = 0xa1

function readWebm(b: Uint8Array): { head: Uint8Array | null; packets: Uint8Array[] } {
  let at = 0
  let head: Uint8Array | null = null
  const packets: Uint8Array[] = []
  const width = (first: number) => Math.clz32(first) - 23
  while (at < b.length) {
    const idLen = width(b[at])
    if (idLen < 1 || idLen > 4) break
    let id = 0
    for (let i = 0; i < idLen; i++) id = id * 256 + b[at + i]
    at += idLen
    const sizeLen = width(b[at])
    if (sizeLen < 1 || sizeLen > 8) break
    let size = b[at] & (0xff >> sizeLen)
    for (let i = 1; i < sizeLen; i++) size = size * 256 + b[at + i]
    at += sizeLen
    if (CONTAINERS.has(id)) continue
    if (id === CODEC_PRIVATE) head = b.slice(at, at + size)
    // A block starts with the track number (1 byte here), a 2-byte time and 1 byte of flags.
    if ((id === SIMPLE_BLOCK || id === BLOCK) && at + size <= b.length && size > 4) packets.push(b.subarray(at + 4, at + size))
    at += size
  }
  return { head, packets }
}

/** How many 48 kHz samples an Opus packet holds (RFC 6716, section 3.1). */
function samplesIn(packet: Uint8Array): number {
  const config = packet[0] >> 3
  const frame = config < 12 ? [480, 960, 1920, 2880][config % 4] : config < 16 ? [480, 960][config % 2] : [120, 240, 480, 960][config % 4]
  const code = packet[0] & 3
  return frame * (code === 0 ? 1 : code === 3 ? (packet[1] ?? 0) & 63 : 2)
}

// ── Ogg writing ──────────────────────────────────────────────────────────────

const CRC = Array.from({ length: 256 }, (_, n) => {
  let c = n << 24
  for (let i = 0; i < 8; i++) c = c & 0x80000000 ? (c << 1) ^ 0x04c11db7 : c << 1
  return c >>> 0
})

function oggPage(packets: Uint8Array[], samples: number, serial: number, index: number, flags: number): Uint8Array {
  const lacing: number[] = []
  for (const p of packets) {
    for (let n = p.length; n >= 255; n -= 255) lacing.push(255)
    lacing.push(p.length % 255)
  }
  const page = new Uint8Array(27 + lacing.length + packets.reduce((n, p) => n + p.length, 0))
  const view = new DataView(page.buffer)
  page.set([0x4f, 0x67, 0x67, 0x53, 0, flags]) // "OggS"
  view.setUint32(6, samples >>> 0, true)
  view.setUint32(10, Math.floor(samples / 2 ** 32), true)
  view.setUint32(14, serial, true)
  view.setUint32(18, index, true)
  page[26] = lacing.length
  page.set(lacing, 27)
  let at = 27 + lacing.length
  for (const p of packets) {
    page.set(p, at)
    at += p.length
  }
  let crc = 0
  for (const byte of page) crc = ((crc << 8) ^ CRC[((crc >>> 24) ^ byte) & 255]) >>> 0
  view.setUint32(22, crc, true)
  return page
}

const PACKETS_PER_PAGE = 50

export function webmToOgg(webm: Uint8Array): Blob {
  const { head, packets } = readWebm(webm)
  if (!packets.length) throw new Error("The recording is empty. Try again.")
  const text = new TextEncoder()
  // "OpusHead", version 1, one channel, no skipped samples, 48 kHz, no gain, default layout.
  const opusHead = head ?? new Uint8Array([...text.encode("OpusHead"), 1, 1, 0, 0, 0x80, 0xbb, 0, 0, 0, 0, 0])
  const vendor = text.encode("OmniConnect")
  const tags = new Uint8Array([...text.encode("OpusTags"), vendor.length, 0, 0, 0, ...vendor, 0, 0, 0, 0])
  const serial = Math.floor(Math.random() * 2 ** 32)
  const pages = [oggPage([opusHead], 0, serial, 0, 2), oggPage([tags], 0, serial, 1, 0)]
  let samples = 0
  for (let i = 0; i < packets.length; i += PACKETS_PER_PAGE) {
    const group = packets.slice(i, i + PACKETS_PER_PAGE)
    samples += group.reduce((n, p) => n + samplesIn(p), 0)
    pages.push(oggPage(group, samples, serial, pages.length, i + PACKETS_PER_PAGE >= packets.length ? 4 : 0))
  }
  return new Blob(pages as BlobPart[], { type: "audio/ogg" })
}

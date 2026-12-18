import { MarkerType, type Edge, type Node } from "@xyflow/react"
import type { BotGraphEdge, BotGraphNode, ChatbotTemplate, GeneratedFlow } from "@/api/automations.api"
import type { BotFlow, BotTrigger } from "@/types/models"
import { translate } from "@/lib/i18n"
import {
  NODE_SPECS, START_ID, fitsFlow, isNodeKind, menuOptions, missingConfig, outputsFor, rows, strings, text, voiceSettings, type BotNodeKind, type Condition,
} from "@/components/bot-builder/node-types"

export type FlowNode = Node<Record<string, unknown>, BotNodeKind>

export const edgeDefaults = { type: "smoothstep", animated: true, markerEnd: { type: MarkerType.ArrowClosed } }

/** Every bot_nodes column the builder writes (BotNode::ATTRIBUTES minus the ones sent separately). */
const COLUMNS = [
  "label", "content_text", "save_variable", "bot_media_id", "buttons", "media_items", "media_with_caption", "input_type",
  "choice_source", "choices", "days_ahead", "conditions", "header_text", "footer_text", "button_text", "whatsapp_flow_id",
  "fallback_enabled", "fallback_message", "fallback_trigger_count", "google_account", "spreadsheet_id", "spreadsheet_name",
  "sheet_name", "data_action", "row_values", "webhook_url", "webhook_method", "webhook_headers", "webhook_body_template",
  "webhook_body_type", "webhook_body_content_type", "webhook_body_params", "webhook_query_params", "webhook_expected_statuses",
  "webhook_response_variables", "attribute_updates", "tags", "assignment_type", "team_ids", "direct_lead_to_owner",
  "skip_offline_users", "assign_outside_working_hours", "assigned_user_id", "trigger_flow_id", "chat_status", "template_id",
  "delay_seconds", "catalog_set_ids", "product_ids", "notify_country_code", "notify_phone", "notify_message_type",
  "notify_template_id", "notify_template_variables", "notify_material_id", "notify_fallback_template_id",
  "notify_fallback_template_variables", "payment_kind", "payment_amount_mode", "payment_amount", "payment_amount_variable",
  "payment_description", "payment_expiry_minutes", "payment_source", "payment_request_id", "ai_chatbot_id", "wait_minutes",
  "search_source", "search_variable", "search_limit", "deal_pipeline_id", "deal_stage_id", "deal_title", "deal_value", "voice_settings",
] as const

const UUID_COLUMNS = new Set([
  "whatsapp_flow_id", "trigger_flow_id", "template_id", "notify_template_id", "notify_material_id", "notify_fallback_template_id", "payment_request_id",
  "ai_chatbot_id", "deal_pipeline_id", "deal_stage_id",
])

/** A Google Sheets URL or a bare id → the id. */
export function spreadsheetIdOf(input: string): string {
  const m = input.match(/\/spreadsheets\/d\/([a-zA-Z0-9_-]+)/)
  return (m ? m[1] : input).trim()
}

const kv = (v: unknown) =>
  rows<{ key?: string; value?: string }>(v)
    .filter((r) => text(r.key))
    .map((r) => ({ key: text(r.key), value: String(r.value ?? "") }))

/** Shape one node's data into exactly what the save validator accepts. */
function columnsOf(kind: BotNodeKind, data: Record<string, unknown>): Record<string, unknown> {
  const out: Record<string, unknown> = {}
  for (const col of COLUMNS) {
    if (!(col in data)) continue
    let v = data[col]
    if (typeof v === "string" && v.trim() === "" && col !== "content_text") v = null
    if (UUID_COLUMNS.has(col) && !v) v = null
    out[col] = v
  }
  if ("buttons" in out) out.buttons = strings(out.buttons).map((b) => b.trim()).filter(Boolean).slice(0, 3)
  if ("choices" in out) out.choices = strings(out.choices).map((c) => c.trim()).filter(Boolean).slice(0, 10)
  if ("tags" in out) out.tags = strings(out.tags).map((t) => t.trim()).filter(Boolean)
  if ("team_ids" in out) out.team_ids = strings(out.team_ids).filter(Boolean)
  if ("catalog_set_ids" in out) out.catalog_set_ids = strings(out.catalog_set_ids).filter(Boolean)
  if ("product_ids" in out) out.product_ids = strings(out.product_ids).filter(Boolean)
  if ("conditions" in out)
    out.conditions = rows<Condition>(out.conditions)
      .filter((c) => (c.source === "tag" ? text(c.value) : text(c.variable)))
      .map((c) =>
        c.source === "tag"
          ? { source: "tag", variable: "", operator: c.operator === "has_not" ? "has_not" : "has", value: text(c.value) }
          : { variable: text(c.variable), operator: c.operator || "equals", value: String(c.value ?? "") },
      )
  if ("row_values" in out)
    out.row_values = rows<{ name?: string; value?: string }>(out.row_values)
      .filter((r) => text(r.name))
      .map((r) => ({ name: text(r.name), value: String(r.value ?? "") }))
  if ("attribute_updates" in out)
    out.attribute_updates = rows<{ type?: string; attribute?: string; value?: string }>(out.attribute_updates)
      .filter((u) => text(u.attribute))
      .map((u) => ({ type: u.type === "variable" ? "variable" : "custom_attribute", attribute: text(u.attribute), value: String(u.value ?? "") }))
  for (const col of ["webhook_headers", "webhook_query_params", "webhook_body_params"] as const) if (col in out) out[col] = kv(out[col])
  if ("webhook_expected_statuses" in out) out.webhook_expected_statuses = strings(out.webhook_expected_statuses).filter((s) => /^[1-5]\d{2}$/.test(s))
  if ("webhook_response_variables" in out)
    out.webhook_response_variables = rows<{ variableName?: string; responsePath?: string; targetType?: string }>(out.webhook_response_variables)
      .filter((r) => text(r.variableName))
      .map((r) => ({ variableName: text(r.variableName), responsePath: text(r.responsePath), targetType: r.targetType === "custom_attribute" ? "custom_attribute" : "variable" }))
  if ("media_items" in out)
    out.media_items = rows<{ bot_media_id?: string; sys_filename?: string; filename?: string; media_type?: string }>(out.media_items)
      .filter((m) => m.bot_media_id && m.sys_filename)
      .map((m) => ({ bot_media_id: m.bot_media_id, sys_filename: m.sys_filename, filename: m.filename ?? m.sys_filename, media_type: m.media_type ?? "document" }))
  if (typeof out.spreadsheet_id === "string") out.spreadsheet_id = spreadsheetIdOf(out.spreadsheet_id)
  for (const col of ["header_text", "footer_text"] as const) if (typeof out[col] === "string") out[col] = (out[col] as string).slice(0, 60)
  for (const col of ["delay_seconds", "payment_expiry_minutes", "days_ahead", "fallback_trigger_count", "wait_minutes", "search_limit"] as const)
    if (col in out) out[col] = out[col] === null || out[col] === "" || Number.isNaN(Number(out[col])) ? null : Math.round(Number(out[col]))
  if ("payment_amount" in out) out.payment_amount = Number(out.payment_amount) > 0 ? Number(out.payment_amount) : null
  if (kind === "google_sheet") out.data_action = "append"
  if ("voice_settings" in out) out.voice_settings = cleanVoiceSettings(out)
  return out
}

/** Voice step settings in the shape the API accepts (empty strings dropped, menu keys unique). */
function cleanVoiceSettings(d: Record<string, unknown>): Record<string, unknown> | null {
  if (!d.voice_settings) return null
  const out: Record<string, unknown> = {}
  for (const [k, v] of Object.entries(voiceSettings(d))) if (v !== "" && v !== null && v !== undefined) out[k] = v
  if ("options" in out) out.options = menuOptions(d).map((o) => ({ key: o.key, label: text(o.label).slice(0, 60) }))
  for (const k of ["timeout", "retries", "max_digits", "dial_timeout", "max_length"]) if (k in out) out[k] = Number.isNaN(Number(out[k])) ? undefined : Math.round(Number(out[k]))
  if (typeof out.number === "string") out.number = out.number.trim()
  return out
}

/** The handle a saved edge leaves from: its condition_value, or the node's plain/default output. */
function handleFor(kind: BotNodeKind, data: Record<string, unknown>, conditionValue: string | null | undefined): string | undefined {
  const outs = outputsFor(kind, data).map((o) => o.id)
  if (conditionValue && outs.includes(conditionValue)) return conditionValue
  if (outs.includes("next")) return "next"
  if (outs.includes("default")) return "default"
  return outs[0]
}

const startNode = (position = { x: 40, y: 160 }): FlowNode => ({ id: START_ID, type: "start", position, data: {}, deletable: false })

/** API flow → canvas (adds the Start node and its edge to the is_start_node step). */
export function toCanvas(flow: Pick<BotFlow, "nodes" | "edges">): { nodes: FlowNode[]; edges: Edge[] } {
  const apiNodes = Array.isArray(flow.nodes) ? flow.nodes : []
  const nodes: FlowNode[] = apiNodes
    .filter((n) => isNodeKind(n.node_type) && n.node_type !== "start")
    .map((n) => {
      const data: Record<string, unknown> = {}
      for (const col of COLUMNS) if (n[col] !== undefined && n[col] !== null) data[col] = n[col]
      // A legacy single-media message → one media item, so the editor shows and keeps it.
      if (!rows(data.media_items).length && n.media && n.bot_media_id)
        data.media_items = [{ bot_media_id: n.media.id, sys_filename: n.media.sys_filename, filename: n.media.filename, media_type: n.media.media_type, url: n.media.url }]
      return { id: n.id, type: n.node_type as BotNodeKind, position: { x: Number(n.position_x ?? 0), y: Number(n.position_y ?? 0) }, data }
    })
  const first = apiNodes.find((n) => n.is_start_node) ?? apiNodes[0]
  const minX = nodes.length ? Math.min(...nodes.map((n) => n.position.x)) : 340
  const startY = first ? Number(first.position_y ?? 160) : 160
  const byId = new Map(nodes.map((n) => [n.id, n]))
  const edges: Edge[] = []
  if (first && byId.has(first.id)) edges.push({ id: `e-start-${first.id}`, source: START_ID, sourceHandle: "next", target: first.id, ...edgeDefaults })
  for (const [i, e] of (Array.isArray(flow.edges) ? flow.edges : []).entries()) {
    const src = byId.get(e.source_node_id)
    if (!src || !byId.has(e.target_node_id)) continue
    edges.push({
      id: e.id ?? `e-${i}-${e.source_node_id}`,
      source: e.source_node_id,
      target: e.target_node_id,
      sourceHandle: handleFor(src.type as BotNodeKind, src.data, e.condition_value),
      ...edgeDefaults,
    })
  }
  return { nodes: [startNode({ x: minX - 300, y: startY }), ...nodes], edges }
}

/** Canvas → the save/import payload. Edges whose handle no longer exists are dropped. */
export function toGraph(nodes: FlowNode[], edges: Edge[]): { nodes: BotGraphNode[]; edges: BotGraphEdge[] } {
  const startTarget = edges.find((e) => e.source === START_ID)?.target
  const real = nodes.filter((n) => n.type !== "start")
  const byId = new Map(real.map((n) => [n.id, n]))
  const graphNodes = real.map<BotGraphNode>((n) => ({
    ...columnsOf(n.type as BotNodeKind, n.data),
    client_id: n.id,
    node_type: n.type as string,
    position_x: Math.round(n.position.x),
    position_y: Math.round(n.position.y),
    is_start_node: n.id === startTarget,
  }))
  const graphEdges: BotGraphEdge[] = []
  for (const e of edges) {
    const src = byId.get(e.source)
    if (!src || !byId.has(e.target)) continue
    const handle = e.sourceHandle ?? "next"
    if (!outputsFor(src.type as BotNodeKind, src.data).some((o) => o.id === handle)) continue
    graphEdges.push({ source_node_id: e.source, target_node_id: e.target, condition_value: handle === "next" ? null : handle, sort_order: graphEdges.length })
  }
  return { nodes: graphNodes, edges: graphEdges }
}

/** Steps in columns from left to right by how far they are from Start; loose steps come last. */
export function arrange(nodes: FlowNode[], edges: Edge[]): FlowNode[] {
  const byId = new Map(nodes.map((n) => [n.id, n]))
  const next = (n: FlowNode) => {
    const order = outputsFor(n.type as BotNodeKind, n.data).map((o) => o.id)
    return edges
      .filter((e) => e.source === n.id && byId.has(e.target))
      .sort((a, b) => order.indexOf(a.sourceHandle ?? "next") - order.indexOf(b.sourceHandle ?? "next"))
      .map((e) => e.target)
  }
  const depth = new Map<string, number>([[START_ID, 0]])
  const queue = [START_ID]
  while (queue.length) {
    const id = queue.shift()!
    const n = byId.get(id)
    for (const t of n ? next(n) : [])
      if (!depth.has(t)) {
        depth.set(t, depth.get(id)! + 1)
        queue.push(t)
      }
  }
  const loose = Math.max(...depth.values()) + 1
  const columns: string[][] = []
  // `depth` keeps the order steps were reached in, so branches stay in the order of their outputs.
  for (const id of [...depth.keys(), ...nodes.filter((n) => !depth.has(n.id)).map((n) => n.id)]) (columns[depth.get(id) ?? loose] ??= []).push(id)
  const height = (id: string) => byId.get(id)?.measured?.height ?? 150
  const place = new Map<string, { x: number; y: number }>()
  for (const [x, ids] of columns.entries()) {
    if (!ids) continue
    let y = -(ids.reduce((sum, id) => sum + height(id), 0) + (ids.length - 1) * 48) / 2
    for (const id of ids) {
      place.set(id, { x: x * 320, y: Math.round(y) })
      y += height(id) + 48
    }
  }
  return nodes.map((n) => ({ ...n, position: place.get(n.id) ?? n.position }))
}

/** The AI's answer to "change this chatbot" → canvas; kept steps stay, everything is laid out again. */
export function editedCanvas(g: GeneratedFlow, before: FlowNode[]): { nodes: FlowNode[]; edges: Edge[] } {
  const old = new Map(before.map((n) => [n.id, n]))
  const flow = toCanvas({
    nodes: g.nodes.map(({ key, ...rest }) => ({ ...rest, id: key, position_x: old.get(key)?.position.x ?? 0, position_y: old.get(key)?.position.y ?? 0 })),
    edges: g.edges.map((e) => ({ source_node_id: e.source_key, target_node_id: e.target_key, condition_value: e.condition_value })),
  })
  return { nodes: arrange(flow.nodes.map((n) => ({ ...n, measured: old.get(n.id)?.measured })), flow.edges), edges: flow.edges }
}

const stepName = (n: FlowNode) => text(n.data.label) || translate(NODE_SPECS[n.type as BotNodeKind]?.label ?? "Step")

/** Everything that keeps the flow from going live. Empty = ready. */
export function flowProblems(nodes: FlowNode[], edges: Edge[], trigger: BotTrigger = "keyword"): string[] {
  const real = nodes.filter((n) => n.type !== "start")
  if (!real.length) return [translate("Add at least one step and connect it to Start.")]
  const problems: string[] = []
  const start = edges.find((e) => e.source === START_ID && real.some((n) => n.id === e.target))
  if (!start) problems.push(translate("Connect a step to Start."))
  else if (trigger === "checkout_abandoned" && real.find((n) => n.id === start.target)?.type !== "template")
    problems.push(translate("Start an abandoned cart chatbot with a template step. The customer hasn't written to you in the last 24 hours, so WhatsApp allows nothing else."))

  const reached = new Set<string>()
  const queue = start ? [start.target] : []
  while (queue.length) {
    const id = queue.shift()!
    if (reached.has(id)) continue
    reached.add(id)
    for (const e of edges) if (e.source === id) queue.push(e.target)
  }
  if (start) {
    const loose = real.filter((n) => !reached.has(n.id))
    if (loose.length) problems.push(translate(loose.length === 1 ? "This step isn't connected to the flow: {steps}." : "These steps aren't connected to the flow: {steps}.", { steps: loose.map(stepName).join(", ") }))
  }
  const voice = trigger === "phone_call"
  for (const n of real) {
    if (!fitsFlow(n.type as BotNodeKind, voice)) {
      problems.push(translate(voice ? "The “{step}” step can't be used on a phone call." : "The “{step}” step works only in voice flows.", { step: stepName(n) }))
      continue
    }
    const missing = missingConfig(n.type as BotNodeKind, n.data)
    if (missing) problems.push(translate("The “{step}” step needs {what}.", { step: stepName(n), what: missing }))
    const wired = (handle: string) => edges.some((e) => e.source === n.id && e.sourceHandle === handle)
    if (n.type === "voice_menu") {
      const open = menuOptions(n.data).map((o) => o.key).filter((k) => !wired(k))
      if (open.length) problems.push(translate(open.length === 1 ? "Connect option {options} of the “{step}” step." : "Connect options {options} of the “{step}” step.", { options: open.join(", "), step: stepName(n) }))
    }
    if (n.type === "voice_hours" && (!wired("open") || !wired("closed"))) problems.push(translate("Connect both the open and the closed paths of the “{step}” step.", { step: stepName(n) }))
    if (n.type === "condition") {
      const open = rows<Condition>(n.data.conditions)
        .map((_, i) => i)
        .filter((i) => !edges.some((e) => e.source === n.id && e.sourceHandle === String(i)))
      if (open.length) problems.push(translate(open.length === 1 ? "Connect rule {rules} of the “{step}” step." : "Connect rules {rules} of the “{step}” step.", { rules: open.map((i) => i + 1).join(", "), step: stepName(n) }))
    }
  }
  return problems
}

/** A template from GET /chatbot-templates → import payload (client_id = the template's node id). */
export function templateGraph(t: ChatbotTemplate): { nodes: BotGraphNode[]; edges: BotGraphEdge[] } {
  const nodes = (t.flow?.nodes ?? []).map<BotGraphNode>(({ id, node_type, position_x, position_y, is_start_node, ...rest }) => ({
    ...rest,
    client_id: id,
    node_type,
    position_x: Number(position_x ?? 0),
    position_y: Number(position_y ?? 0),
    is_start_node: !!is_start_node,
  }))
  const edges = (t.flow?.edges ?? []).map<BotGraphEdge>((e, i) => ({
    source_node_id: e.source_node_id,
    target_node_id: e.target_node_id,
    condition_value: e.condition_value ?? null,
    sort_order: i,
  }))
  return { nodes, edges }
}

/** An AI draft (generator `key`s, no positions) → import payload laid out left to right by depth. */
export function generatedGraph(g: GeneratedFlow): { nodes: BotGraphNode[]; edges: BotGraphEdge[] } {
  const list = (g.nodes ?? []).filter((n) => isNodeKind(n.node_type))
  const keys = new Set(list.map((n) => n.key))
  const edges = (g.edges ?? []).filter((e) => keys.has(e.source_key) && keys.has(e.target_key))
  const start = list.find((n) => n.is_start_node) ?? list[0]
  const depth = new Map<string, number>()
  if (start) {
    depth.set(start.key, 0)
    const queue = [start.key]
    while (queue.length) {
      const k = queue.shift()!
      for (const e of edges)
        if (e.source_key === k && !depth.has(e.target_key)) {
          depth.set(e.target_key, depth.get(k)! + 1)
          queue.push(e.target_key)
        }
    }
  }
  const maxDepth = Math.max(0, ...depth.values())
  const perLayer = new Map<number, number>()
  const nodes = list.map<BotGraphNode>((n) => {
    const { key, node_type, ...rest } = n
    const layer = depth.get(key) ?? maxDepth + 1
    const row = perLayer.get(layer) ?? 0
    perLayer.set(layer, row + 1)
    delete rest.is_start_node
    return { ...rest, client_id: key, node_type, position_x: 340 + layer * 320, position_y: 80 + row * 220, is_start_node: n === start }
  })
  return {
    nodes,
    edges: edges.map((e, i) => ({ source_node_id: e.source_key, target_node_id: e.target_key, condition_value: e.condition_value ?? null, sort_order: i })),
  }
}

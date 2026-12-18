import { botApi, type BotFlowFields, type BotGraphEdge, type BotGraphNode } from "@/api/automations.api"
import { ApiError } from "@/lib/http"
import { translate } from "@/lib/i18n"
import type { BotFlow } from "@/types/models"

/** Import a graph as a new draft; a taken name gets a numbered variant instead of failing. */
export async function importDraft(fields: BotFlowFields, graph: { nodes: BotGraphNode[]; edges: BotGraphEdge[] }): Promise<BotFlow> {
  const base = fields.name.trim().slice(0, 240)
  for (let n = 1; n <= 20; n++) {
    try {
      return await botApi.import({ ...fields, name: n === 1 ? base : `${base} (${n})`, is_active: false, ...graph })
    } catch (e) {
      if (!(e instanceof ApiError && e.status === 409)) throw e
    }
  }
  throw new Error(translate("A chatbot with this name already exists. Choose another name."))
}

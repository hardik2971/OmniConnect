import { http } from "@/lib/http"
import type { ListParams } from "@/types/api"
import type { AdLead } from "@/types/models"

/** `from`/`to` are dates (YYYY-MM-DD) in the workspace's timezone, both included. */
export interface LeadFilters {
  from?: string
  to?: string
}

export const leadsApi = {
  list: (params?: ListParams & LeadFilters) => http.list<AdLead>("/leads", params),
  export: (params?: LeadFilters & { search?: string }) => http.blob("/leads/export", { ...params }),
}

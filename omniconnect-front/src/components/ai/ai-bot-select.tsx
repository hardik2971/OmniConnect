"use client"

import { useQuery } from "@tanstack/react-query"
import { aiChatbotsApi } from "@/api/ai-chatbots.api"
import { Select } from "@/components/ui/input"
import { useT } from "@/lib/i18n"

/** Which AI agent answers. Hidden while there is nothing to choose from. */
export function AiBotSelect({ value, onChange, className, disabled }: { value?: string | null; onChange: (id: string | null) => void; className?: string; disabled?: boolean }) {
  const t = useT()
  const bots = useQuery({ queryKey: ["ai-chatbots", "names"], queryFn: aiChatbotsApi.names })
  if (!bots.data?.length) return null
  const main = bots.data.find((b) => b.is_default && b.is_active)
  return (
    <Select aria-label={t("AI agent")} value={value ?? ""} onChange={(e) => onChange(e.target.value || null)} className={className} disabled={disabled}>
      <option value="">{main ? t("Main agent ({name})", { name: main.name }) : t("Standard agent, reads all knowledge")}</option>
      {bots.data.map((b) => (
        <option key={b.id} value={b.id} disabled={!b.is_active}>
          {b.name}
          {b.is_active ? "" : ` ${t("(off)")}`}
        </option>
      ))}
    </Select>
  )
}

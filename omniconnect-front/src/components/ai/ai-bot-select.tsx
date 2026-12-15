"use client"

import { useQuery } from "@tanstack/react-query"
import { aiChatbotsApi } from "@/api/ai-chatbots.api"
import { Select } from "@/components/ui/input"

/** Which AI agent answers. Hidden while there is nothing to choose from. */
export function AiBotSelect({ value, onChange, className, disabled }: { value?: string | null; onChange: (id: string | null) => void; className?: string; disabled?: boolean }) {
  const bots = useQuery({ queryKey: ["ai-chatbots", "names"], queryFn: aiChatbotsApi.names })
  if (!bots.data?.length) return null
  const main = bots.data.find((b) => b.is_default && b.is_active)
  return (
    <Select aria-label="AI agent" value={value ?? ""} onChange={(e) => onChange(e.target.value || null)} className={className} disabled={disabled}>
      <option value="">{main ? `Main agent (${main.name})` : "Standard agent, reads all knowledge"}</option>
      {bots.data.map((b) => (
        <option key={b.id} value={b.id} disabled={!b.is_active}>
          {b.name}
          {b.is_active ? "" : " (off)"}
        </option>
      ))}
    </Select>
  )
}

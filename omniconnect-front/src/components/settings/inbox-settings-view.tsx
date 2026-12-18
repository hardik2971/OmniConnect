"use client"

import { useQuery } from "@tanstack/react-query"
import { PageHeader } from "@/components/shared/page-header"
import { SettingsFormCard } from "@/components/shared/settings-form"
import { chatbotSettingsApi, inboxPreferencesApi, inboxSettingsApi } from "@/api/settings.api"
import { botApi } from "@/api/automations.api"

type Values = Record<string, unknown>
const int = (v: unknown, fallback = 0) => {
  const n = Number.parseInt(String(v ?? ""), 10)
  return Number.isFinite(n) && n >= 0 ? n : fallback
}
const text = (v: unknown) => (typeof v === "string" && v.trim() ? v.trim() : null)

export function InboxSettingsView() {
  const flows = useQuery({ queryKey: ["bot-flows", "options"], queryFn: () => botApi.list({ per_page: 100 }) })
  const flowOptions = (flows.data?.items ?? []).filter((f) => f.trigger_type !== "phone_call").map((f) => ({ value: f.id, label: f.is_active === false ? `${f.name} (off)` : f.name }))

  return (
    <>
      <PageHeader title="Inbox & chatbot" description="How new conversations are assigned, and how the chatbot behaves." />
      <div className="space-y-5">
        <SettingsFormCard
          title="Team inbox"
          description="Rules for the whole workspace."
          queryKey={["inbox-settings"]}
          load={() => inboxSettingsApi.get() as unknown as Promise<Values>}
          save={(v) => inboxSettingsApi.update(v)}
          toBody={(v) => ({
            auto_assign_mode: v.auto_assign_mode || "off",
            max_open_per_agent: int(v.max_open_per_agent),
            auto_resolve_hours: int(v.auto_resolve_hours),
            welcome_enabled: Boolean(v.welcome_enabled),
            welcome_message: text(v.welcome_message),
          })}
          fields={[
            {
              name: "auto_assign_mode",
              label: "Assign new customer messages",
              type: "select",
              placeholder: "Select…",
              hint: "Unassigned chats go to a member of the chat's team (or the default team). Chats a chatbot is handling are left to it.",
              options: [
                { value: "off", label: "Don't assign automatically" },
                { value: "round_robin", label: "Round robin: take turns" },
                { value: "least_busy", label: "To the member with the fewest open chats" },
              ],
            },
            { name: "max_open_per_agent", label: "Max open chats per member", type: "number", min: 0, max: 1000, hint: "Members at this limit are skipped. 0 means no limit." },
            { name: "auto_resolve_hours", label: "Auto-solve after (hours of silence)", type: "number", min: 0, max: 720, hint: "0 means never." },
            { name: "welcome_enabled", label: "Send a welcome message", type: "switch" },
            {
              name: "welcome_message",
              label: "Welcome message",
              type: "textarea",
              max: 1024,
              hint: "Sent when a contact starts a chat during business hours and no keyword rule replied. Outside hours, the away message is sent instead.",
            },
          ]}
        />
        <SettingsFormCard
          title="Your inbox preferences"
          description="Only affect you."
          queryKey={["team-inbox-settings"]}
          load={() => inboxPreferencesApi.get() as unknown as Promise<Values>}
          save={(v) => inboxPreferencesApi.update(v)}
          toBody={(v) => ({ show_agent_name: Boolean(v.show_agent_name), show_typing_indicator: Boolean(v.show_typing_indicator) })}
          fields={[
            { name: "show_agent_name", label: "Sign my replies with my name", type: "switch", hint: "The customer sees your name in bold above each text reply." },
            { name: "show_typing_indicator", label: "Show customers when I'm typing", type: "switch", hint: "Only while their 24-hour window is open." },
          ]}
        />
        <SettingsFormCard
          title="Chatbot"
          description="Defaults for every chatbot flow."
          queryKey={["chatbot-settings"]}
          load={() => chatbotSettingsApi.get() as unknown as Promise<Values>}
          save={(v) => chatbotSettingsApi.update(v)}
          toForm={(v) => ({ ...v, default_flow_id: v.default_flow_id ?? "" })}
          toBody={(v) => ({
            default_flow_id: text(v.default_flow_id),
            fallback_enabled: Boolean(v.fallback_enabled),
            fallback_message: text(v.fallback_message),
            fallback_max_triggers: Math.min(10, Math.max(1, int(v.fallback_max_triggers, 3))),
            timer_minutes: Math.min(1440, int(v.timer_minutes)),
            exit_notification_enabled: Boolean(v.exit_notification_enabled),
            exit_notification_message: text(v.exit_notification_message),
            exit_notification_minutes_before: Math.min(60, int(v.exit_notification_minutes_before, 5)),
          })}
          fields={[
            {
              name: "default_flow_id",
              label: "Default chatbot",
              type: "select",
              placeholder: "None",
              options: flowOptions,
              full: true,
              hint: "Starts for unassigned chats when no keyword matched another flow. It must be turned on.",
            },
            { name: "fallback_enabled", label: "Reply when the bot doesn't understand", type: "switch" },
            { name: "fallback_max_triggers", label: "Give up after (misunderstood replies)", type: "number", min: 1, max: 10 },
            { name: "fallback_message", label: "Didn't-understand reply", type: "textarea", max: 1024 },
            { name: "timer_minutes", label: "End a bot session after (minutes idle)", type: "number", min: 0, max: 1440, hint: "0 means sessions never time out." },
            { name: "exit_notification_minutes_before", label: "Warn this many minutes before ending", type: "number", min: 0, max: 60 },
            { name: "exit_notification_enabled", label: "Warn the customer before the session ends", type: "switch" },
            { name: "exit_notification_message", label: "Warning message", type: "textarea", max: 1024 },
          ]}
        />
      </div>
    </>
  )
}

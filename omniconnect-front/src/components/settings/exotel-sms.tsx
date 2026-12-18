"use client"

import type { ChannelConnection, ExotelSetting } from "@/api/channels.api"
import { Field, Input, Select } from "@/components/ui/input"
import { CopyButton } from "@/components/shared/copy-button"
import { T } from "@/lib/i18n"

/** Exotel's two API regions (shown in Settings, API settings of the Exotel dashboard). */
export const EXOTEL_REGIONS = [
  { value: "api.exotel.com", label: "Singapore (api.exotel.com)" },
  { value: "api.in.exotel.com", label: "Mumbai (api.in.exotel.com)" },
] as const

export const EXOTEL_SETTINGS: ExotelSetting[] = ["dlt_entity_id", "dlt_template_id", "sender_id"]

type Values = Record<string, string>

function TextField({ id, label, hint, value, onChange, placeholder, secret, required }: {
  id: string
  label: string
  hint?: string
  value: string
  onChange: (v: string) => void
  placeholder?: string
  secret?: boolean
  required?: boolean
}) {
  return (
    <Field label={label} htmlFor={id} hint={hint} required={required}>
      <Input
        id={id}
        type={secret ? "password" : "text"}
        autoComplete={secret ? "new-password" : "off"}
        spellCheck={false}
        placeholder={placeholder}
        value={value}
        onChange={(e) => onChange(e.target.value)}
      />
    </Field>
  )
}

export function ExotelRegion({ id, value, onChange }: { id: string; value: string; onChange: (v: string) => void }) {
  return (
    <Field label="Region" htmlFor={id} hint="Shown next to the API keys in the Exotel dashboard." required>
      <Select id={id} value={value} onChange={(e) => onChange(e.target.value)}>
        {EXOTEL_REGIONS.map((r) => (
          <option key={r.value} value={r.value}>
            {r.label}
          </option>
        ))}
      </Select>
    </Field>
  )
}

/** India's DLT rules: the entity ID, sender ID and a default template ID. Empty fields are left out. */
export function ExotelDltFields({ prefix, v, set }: { prefix: string; v: Values; set: (key: string, value: string) => void }) {
  return (
    <div className="space-y-3 rounded-xl border border-border p-3">
      <p className="text-sm text-muted">
        <T>For SMS to numbers in India, operators accept only text that matches a template approved on the DLT portal. Enter the IDs from your DLT account.</T>
      </p>
      <TextField id={`${prefix}-dlt-entity`} label="DLT entity ID" hint="Needed for every SMS to a number in India." value={v.dlt_entity_id ?? ""} onChange={(x) => set("dlt_entity_id", x)} />
      <TextField id={`${prefix}-sender`} label="Sender ID" hint="Optional. Your approved header, like SHOPIN. Without it, SMS are sent from the ExoPhone." value={v.sender_id ?? ""} onChange={(x) => set("sender_id", x)} />
      <TextField
        id={`${prefix}-dlt-template`}
        label="DLT template ID"
        hint="Optional. Sent with every SMS from this number, so only text that matches this one template gets through. Leave it empty if Exotel matches templates for your account."
        value={v.dlt_template_id ?? ""}
        onChange={(x) => set("dlt_template_id", x)}
      />
    </div>
  )
}

/** Keys and number for a new Exotel connection. */
export function ExotelConnectFields({ v, set }: { v: Values; set: (key: string, value: string) => void }) {
  return (
    <>
      <p className="text-sm text-muted">
        <T>You need your own Exotel account with an ExoPhone that can send SMS. Exotel bills you for every message. You find the API key, the API token, the account SID and the region in Settings, API settings of the Exotel dashboard.</T>
      </p>
      <TextField id="ch-api_key" label="API key" value={v.api_key ?? ""} onChange={(x) => set("api_key", x)} required />
      <TextField id="ch-api_token" label="API token" secret value={v.api_token ?? ""} onChange={(x) => set("api_token", x)} required />
      <TextField id="ch-account_sid" label="Account SID" value={v.account_sid ?? ""} onChange={(x) => set("account_sid", x)} required />
      <ExotelRegion id="ch-subdomain" value={v.subdomain || EXOTEL_REGIONS[0].value} onChange={(x) => set("subdomain", x)} />
      <TextField id="ch-phone_number" label="ExoPhone" placeholder="08047112345" hint="The number as shown in ExoPhones in the Exotel dashboard." value={v.phone_number ?? ""} onChange={(x) => set("phone_number", x)} required />
      <ExotelDltFields prefix="ch" v={v} set={set} />
    </>
  )
}

/** Where to paste our address in the Exotel dashboard, so incoming SMS reach the inbox. */
export function ExotelSetup({ c }: { c: ChannelConnection }) {
  if (!c.webhook_url) return null
  return (
    <div className="space-y-3 rounded-xl border border-border p-3 text-sm">
      <p className="font-medium">
        <T>Receive SMS in the inbox</T>
      </p>
      <Field label="Address for incoming SMS" htmlFor={`exo-hook-${c.id}`} hint="Keep it private: anyone with this address can post messages to your inbox.">
        <div className="flex gap-2">
          <Input id={`exo-hook-${c.id}`} readOnly value={c.webhook_url} className="font-mono text-xs" />
          <CopyButton value={c.webhook_url} />
        </div>
      </Field>
      <ol className="list-decimal space-y-1 pl-5 text-muted">
        <li>
          <T>In the Exotel dashboard, open App Bazaar and create an SMS app, or edit the one your ExoPhone already uses.</T>
        </li>
        <li>
          <T>Add the Passthru applet and paste the address above as its URL. Save the app.</T>
        </li>
        <li>
          <T>In ExoPhones, choose this app for incoming SMS on your number.</T>
        </li>
      </ol>
      <p className="text-muted">
        <T>Delivery reports need no setup: every SMS tells Exotel where to report. Incoming SMS must be switched on for your ExoPhone by Exotel; ask Exotel support if replies do not arrive.</T>
      </p>
    </div>
  )
}

"use client"

import { useState } from "react"
import Link from "next/link"
import { useQuery } from "@tanstack/react-query"
import { Music, Plus, Upload, X } from "lucide-react"
import { toast } from "sonner"
import { botApi } from "@/api/automations.api"
import { voiceBotsApi } from "@/api/phone.api"
import { Button } from "@/components/ui/button"
import { Field, Input, Select, Textarea } from "@/components/ui/input"
import { Switch } from "@/components/ui/switch"
import { MENU_KEYS, menuOptions, rows, text, voiceSettings, type MenuOption, type VoiceNodeType } from "@/components/bot-builder/node-types"
import { errorMessage } from "@/lib/http"
import { T, useT } from "@/lib/i18n"

type Data = Record<string, unknown>

const WORDS_HINT = "Read aloud to the caller. Use {{variable}} for saved answers and contact details, e.g. {{name}}."

const PROMPTS: Partial<Record<VoiceNodeType, string>> = {
  voice_say: "Words to say",
  voice_menu: "Words before the options",
  voice_digits: "What to ask for",
  voice_speech: "Question",
  voice_record: "Words before the beep",
  voice_hangup: "Last words (optional)",
}

function NumberField({ label, hint, value, min, max, onChange }: { label: string; hint?: string; value: number | undefined; min: number; max: number; onChange: (v: number) => void }) {
  return (
    <Field label={label} hint={hint}>
      <Input type="number" min={min} max={max} value={value ?? ""} onChange={(e) => onChange(Math.min(max, Math.max(min, Number(e.target.value) || min)))} />
    </Field>
  )
}

/** Settings of the voice steps in the inspector. */
export function VoiceFields({ flowId, kind, data, onChange }: { flowId: string; kind: VoiceNodeType; data: Data; onChange: (patch: Data) => void }) {
  const t = useT()
  const s = voiceSettings(data)
  const setS = (patch: Record<string, unknown>) => onChange({ voice_settings: { ...s, ...patch } })
  const voices = useQuery({ queryKey: ["phone", "voices"], queryFn: voiceBotsApi.voices, staleTime: Infinity })
  const bots = useQuery({ queryKey: ["voice-bots", "names"], queryFn: voiceBotsApi.names, enabled: kind === "voice_bot" })
  const [uploading, setUploading] = useState(false)
  const options = menuOptions(data)
  const setOptions = (next: MenuOption[]) => setS({ options: next })
  const audio = rows<{ filename?: string; media_type?: string; url?: string }>(data.media_items).find((m) => m.media_type === "audio")

  const upload = async (file: File) => {
    setUploading(true)
    try {
      const r = await botApi.uploadMedia(flowId, file)
      if (r.media_type !== "audio") throw new Error(t("Choose an MP3 or WAV file."))
      onChange({ media_items: [{ bot_media_id: r.id, sys_filename: r.sys_filename, filename: r.filename, media_type: "audio", url: r.url }] })
    } catch (err) {
      toast.error(errorMessage(err))
    } finally {
      setUploading(false)
    }
  }

  const prompt = PROMPTS[kind]
  const listens = kind === "voice_menu" || kind === "voice_digits" || kind === "voice_speech"

  return (
    <>
      {prompt && (
        <Field label={prompt} hint={WORDS_HINT}>
          <Textarea aria-label={t(prompt)} value={String(data.content_text ?? "")} onChange={(e) => onChange({ content_text: e.target.value })} className="min-h-[90px]" maxLength={2000} />
        </Field>
      )}
      {prompt && (
        <Field label="Voice" hint="The flow's voice unless you pick another one for this step.">
          <Select aria-label={t("Voice")} value={text(s.voice)} onChange={(e) => setS({ voice: e.target.value || null })}>
            <option value="">The flow&apos;s voice</option>
            {(voices.data ?? []).map((v) => (
              <option key={v.id} value={v.id}>
                {v.name}, {v.language_name}
              </option>
            ))}
          </Select>
        </Field>
      )}

      {kind === "voice_play" && (
        <Field label="Audio file" hint="MP3 or WAV, up to 15 MB.">
          <div className="space-y-1.5">
            {audio && (
              <div className="space-y-1.5 rounded-lg border border-border px-2 py-1.5 text-sm">
                <div className="flex items-center gap-2">
                  <Music className="size-4 shrink-0 text-muted" />
                  <span className="min-w-0 flex-1 truncate">{audio.filename}</span>
                  <Button variant="ghost" size="icon-sm" aria-label="Remove the audio file" onClick={() => onChange({ media_items: [] })}>
                    <X />
                  </Button>
                </div>
                {audio.url && <audio controls preload="none" src={audio.url} className="h-8 w-full" />}
              </div>
            )}
            <label className="inline-flex h-9 cursor-pointer items-center gap-2 rounded-[10px] border border-border px-3 text-sm hover:bg-surface-2">
              <Upload className="size-4" /> {t(uploading ? "Uploading…" : audio ? "Replace the file" : "Upload a file")}
              <input
                type="file"
                hidden
                disabled={uploading}
                accept=".mp3,.wav,audio/mpeg,audio/wav,audio/x-wav"
                onChange={(e) => {
                  const f = e.target.files?.[0]
                  e.target.value = ""
                  if (f) void upload(f)
                }}
              />
            </label>
          </div>
        </Field>
      )}

      {kind === "voice_menu" && (
        <Field label="Options" hint="Each key gets its own path on the canvas.">
          <div className="space-y-1.5">
            {options.map((o, i) => (
              <div key={o.key} className="grid grid-cols-[72px_1fr_auto] gap-1.5">
                <Select
                  aria-label={t("Key of option {n}", { n: i + 1 })}
                  className="h-9"
                  value={o.key}
                  onChange={(e) => setOptions(options.map((x, j) => (j === i ? { ...x, key: e.target.value } : x)))}
                >
                  {MENU_KEYS.filter((k) => k === o.key || !options.some((x) => x.key === k)).map((k) => (
                    <option key={k} value={k}>
                      {k}
                    </option>
                  ))}
                </Select>
                <Input
                  className="h-9"
                  aria-label={t("Name of option {n}", { n: i + 1 })}
                  maxLength={60}
                  placeholder="Sales"
                  value={o.label ?? ""}
                  onChange={(e) => setOptions(options.map((x, j) => (j === i ? { ...x, label: e.target.value } : x)))}
                />
                <Button variant="ghost" size="icon-sm" className="size-9" aria-label="Remove option" onClick={() => setOptions(options.filter((_, j) => j !== i))}>
                  <X />
                </Button>
              </div>
            ))}
            {options.length < MENU_KEYS.length && (
              <Button variant="ghost" size="sm" onClick={() => setOptions([...options, { key: MENU_KEYS.find((k) => !options.some((o) => o.key === k))!, label: "" }])}>
                <Plus /> Add option
              </Button>
            )}
          </div>
        </Field>
      )}

      {(kind === "voice_digits" || kind === "voice_speech") && (
        <Field label="Save in" hint="Use it later as {{variable}} or in a condition.">
          <Input list="bot-variables" value={text(data.save_variable)} maxLength={255} onChange={(e) => onChange({ save_variable: e.target.value.replace(/\s+/g, "_") })} placeholder={kind === "voice_digits" ? "order_number" : "reason"} />
        </Field>
      )}
      {kind === "voice_digits" && (
        <div className="grid grid-cols-2 gap-2">
          <NumberField label="Most keys" value={s.max_digits ?? 6} min={1} max={20} onChange={(v) => setS({ max_digits: v })} />
          <Field label="Ends with">
            <Select value={s.finish_on_key ?? "#"} onChange={(e) => setS({ finish_on_key: e.target.value })}>
              <option value="#"># key</option>
              <option value="*">* key</option>
            </Select>
          </Field>
        </div>
      )}

      {listens && (
        <>
          <div className="grid grid-cols-2 gap-2">
            <NumberField label="Wait (seconds)" value={s.timeout ?? 6} min={1} max={30} onChange={(v) => setS({ timeout: v })} />
            <NumberField label="Ask again" hint="Times, before the other path." value={s.retries ?? 2} min={0} max={5} onChange={(v) => setS({ retries: v })} />
          </div>
          {kind === "voice_menu" && (
            <Field label="After a wrong key" hint="Leave empty for a standard sentence.">
              <Input value={s.invalid_text ?? ""} maxLength={500} onChange={(e) => setS({ invalid_text: e.target.value })} placeholder="Sorry, that is not one of the options." />
            </Field>
          )}
          <Field label="When nothing comes in" hint="Leave empty for a standard sentence.">
            <Input value={s.no_input_text ?? ""} maxLength={500} onChange={(e) => setS({ no_input_text: e.target.value })} placeholder="Sorry, I did not get that." />
          </Field>
          <p className="text-xs text-muted">{t("When the caller still doesn't answer, the call follows the other path, or ends with a goodbye if it isn't connected.")}</p>
        </>
      )}

      {kind === "voice_transfer" && (
        <>
          <Field label="Number" hint="With the country code, like +14155550123.">
            <Input value={s.number ?? ""} maxLength={32} inputMode="tel" onChange={(e) => setS({ number: e.target.value })} placeholder="+14155550123" />
          </Field>
          <Field label="Show the person">
            <Select value={s.caller_id ?? "line"} onChange={(e) => setS({ caller_id: e.target.value })}>
              <option value="line">Your phone number</option>
              <option value="caller">The caller&apos;s number</option>
            </Select>
          </Field>
          <NumberField label="Ring for (seconds)" value={s.dial_timeout ?? 25} min={5} max={60} onChange={(v) => setS({ dial_timeout: v })} />
          <p className="text-xs text-muted">{t("When nobody answers, the call follows the “Nobody answers” path, or ends with an apology.")}</p>
        </>
      )}

      {kind === "voice_record" && (
        <>
          <NumberField label="Longest message (seconds)" value={s.max_length ?? 120} min={5} max={600} onChange={(v) => setS({ max_length: v })} />
          <label className="flex items-center justify-between gap-3 text-sm">
            {t("Play a beep first")}
            <Switch checked={s.beep !== false} onCheckedChange={(v) => setS({ beep: v })} label={t("Play a beep first")} />
          </label>
          <p className="text-xs text-muted">{t("The message is saved with the call. Listen to it under Calling, Calls.")}</p>
        </>
      )}

      {kind === "voice_bot" && (
        <>
          <Field label="Voice bot">
            <Select value={text(s.voice_bot_id)} onChange={(e) => setS({ voice_bot_id: e.target.value || null })}>
              <option value="">Choose a voice bot</option>
              {(bots.data ?? []).map((b) => (
                <option key={b.id} value={b.id}>
                  {b.name}
                  {b.is_active === false ? " (off)" : ""}
                </option>
              ))}
            </Select>
          </Field>
          <p className="text-xs text-muted">{t("The flow ends here. The voice bot greets the caller and holds the rest of the call.")}</p>
        </>
      )}

      {kind === "voice_hours" && (
        <p className="text-sm text-muted">
          <T>Follows the open or the closed path by your</T>{" "}
          <Link href="/settings/business-hours" className="font-medium text-primary underline">
            <T>business hours</T>
          </Link>
          <T>. Without business hours switched on, you count as open.</T>
        </p>
      )}
    </>
  )
}

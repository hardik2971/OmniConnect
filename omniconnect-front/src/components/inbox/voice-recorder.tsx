"use client"

import { useEffect, useRef, useState } from "react"
import { SendHorizonal, Square, Trash2 } from "lucide-react"
import { toast } from "sonner"
import { Button } from "@/components/ui/button"
import { Dialog } from "@/components/ui/dialog"
import { errorMessage } from "@/lib/http"
import { recordingType, toVoiceFile } from "@/lib/voice-note"
import { T, translate, useT } from "@/lib/i18n"

const MAX_SECONDS = 15 * 60

const clock = (s: number) => `${Math.floor(s / 60)}:${String(s % 60).padStart(2, "0")}`

/** Records a voice note, lets the agent listen to it, then sends or discards it. Recording starts as it opens. */
export function VoiceRecorder({ onClose, onSend }: { onClose: () => void; onSend: (file: File) => Promise<void> }) {
  const [state, setState] = useState<"asking" | "recording" | "ready" | "sending" | "denied">("asking")
  const [seconds, setSeconds] = useState(0)
  const [take, setTake] = useState<{ file: File; url: string } | null>(null)
  const [attempt, setAttempt] = useState(0)
  const t = useT()
  const recorder = useRef<MediaRecorder | null>(null)

  useEffect(() => {
    let cancelled = false
    let stream: MediaStream | null = null
    let timer: ReturnType<typeof setInterval> | undefined
    const start = async () => {
      const type = recordingType()
      if (!type) {
        toast.error(translate("This browser can't record sound. Attach an audio file instead."))
        return onClose()
      }
      try {
        stream = await navigator.mediaDevices.getUserMedia({ audio: { channelCount: 1, echoCancellation: true, noiseSuppression: true } })
      } catch (e) {
        if (cancelled) return
        const missing = e instanceof DOMException && e.name === "NotFoundError"
        if (!missing) return setState("denied")
        toast.error(translate("No microphone found."))
        return onClose()
      }
      if (cancelled) return stream.getTracks().forEach((t) => t.stop())
      const parts: Blob[] = []
      const r = new MediaRecorder(stream, { mimeType: type, audioBitsPerSecond: 32000 })
      recorder.current = r
      r.ondataavailable = (e) => e.data.size && parts.push(e.data)
      r.onstop = async () => {
        clearInterval(timer)
        stream?.getTracks().forEach((t) => t.stop())
        if (cancelled) return
        try {
          const file = await toVoiceFile(new Blob(parts, { type }))
          if (cancelled) return
          setTake({ file, url: URL.createObjectURL(file) })
          setState("ready")
        } catch (e) {
          toast.error(errorMessage(e))
          onClose()
        }
      }
      r.start()
      const began = Date.now()
      setSeconds(0)
      setState("recording")
      timer = setInterval(() => {
        const s = Math.floor((Date.now() - began) / 1000)
        setSeconds(s)
        if (s >= MAX_SECONDS && r.state === "recording") r.stop()
      }, 250)
    }
    void start()
    return () => {
      cancelled = true
      clearInterval(timer)
      if (recorder.current?.state === "recording") recorder.current.stop()
      stream?.getTracks().forEach((t) => t.stop())
    }
    // onClose is an inline arrow: restarting on every parent render would cut the recording.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [attempt])

  useEffect(() => () => void (take && URL.revokeObjectURL(take.url)), [take])

  if (state === "denied")
    return (
      <Dialog
        open
        onClose={onClose}
        size="sm"
        title="Allow the microphone"
        footer={
          <>
            <Button variant="ghost" onClick={onClose}>
              Cancel
            </Button>
            <Button
              onClick={() => {
                setState("asking")
                setAttempt((n) => n + 1)
              }}
            >
              Try again
            </Button>
          </>
        }
      >
        <p className="text-sm text-muted"><T>Your browser is blocking the microphone for this site. Allow it in the site settings next to the address bar, then try again.</T></p>
      </Dialog>
    )

  return (
    <div className="flex min-h-[50px] items-center gap-2 rounded-2xl border border-border bg-bg/60 p-1.5" role="group" aria-label={t("Voice note")}>
      <Button variant="ghost" size="icon-sm" aria-label="Discard voice note" disabled={state === "sending"} onClick={onClose} className="hover:text-danger">
        <Trash2 />
      </Button>
      {take ? (
        <audio src={take.url} controls className="h-9 min-w-0 flex-1" aria-label={t("Listen to your voice note")} />
      ) : (
        <p className="flex flex-1 items-center gap-2 text-sm" aria-live="polite">
          <span className={state === "recording" ? "size-2.5 animate-pulse rounded-full bg-danger" : "size-2.5 rounded-full bg-border"} />
          {state === "recording" ? <span><T>Recording</T> <span className="tabular-nums">{clock(seconds)}</span></span> : t("Waiting for the microphone")}
        </p>
      )}
      {take ? (
        <Button
          size="icon-sm"
          aria-label="Send voice note"
          className="rounded-xl"
          loading={state === "sending"}
          onClick={async () => {
            setState("sending")
            await onSend(take.file)
            onClose()
          }}
        >
          {state !== "sending" && <SendHorizonal />}
        </Button>
      ) : (
        <Button size="icon-sm" variant="danger" aria-label="Stop recording" className="rounded-xl" disabled={state !== "recording"} onClick={() => recorder.current?.stop()}>
          <Square />
        </Button>
      )}
    </div>
  )
}

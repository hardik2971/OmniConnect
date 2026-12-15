"use client"

import { useEffect, useRef } from "react"
import { useQueryClient } from "@tanstack/react-query"
import { toast } from "sonner"
import { callingApi } from "@/api/calling.api"
import { translate } from "@/lib/i18n"

const TYPES = ["audio/webm;codecs=opus", "audio/mp4"]
/** The call is closed on the server a moment after it ends here. */
const WAITS_MS = [3_000, 5_000, 15_000]

function record(stream: MediaStream, mimeType: string) {
  const parts: Blob[] = []
  const recorder = new MediaRecorder(stream, { mimeType, audioBitsPerSecond: 24_000 })
  const stopped = new Promise<void>((done) => recorder.addEventListener("stop", () => done()))
  recorder.addEventListener("dataavailable", (e) => e.data.size && parts.push(e.data))
  recorder.start(10_000)
  return {
    recorder,
    finish: async () => {
      // It stops by itself when the tracks end with the call.
      if (recorder.state !== "inactive") recorder.stop()
      await stopped
      return new Blob(parts, { type: mimeType.split(";")[0] })
    },
  }
}

/**
 * Records both sides of a call in this browser while `callId` is set, and sends the sound to be written out when
 * the call ends. The server deletes the sound afterwards.
 */
export function useCallRecording(callId: string | null, local: MediaStream | null, remote: MediaStream | null, paused: boolean) {
  const qc = useQueryClient()
  const running = useRef<MediaRecorder[]>([])
  const pausedRef = useRef(paused)

  useEffect(() => {
    const type = typeof MediaRecorder === "undefined" ? undefined : TYPES.find((x) => MediaRecorder.isTypeSupported(x))
    if (!callId || !local || !remote?.getAudioTracks().length || !type) return
    let sides: ReturnType<typeof record>[]
    try {
      sides = [record(local, type), record(remote, type)]
    } catch (e) {
      console.warn("[call] recording not possible", e)
      return
    }
    running.current = sides.map((s) => s.recorder)
    if (pausedRef.current) running.current.forEach((r) => r.pause())
    return () => {
      running.current = []
      void (async () => {
        const [agent, customer] = await Promise.all(sides.map((s) => s.finish()))
        if (!agent.size && !customer.size) return
        for (const [i, wait] of WAITS_MS.entries()) {
          await new Promise((r) => setTimeout(r, wait))
          try {
            await callingApi.recording(callId, agent, customer)
            qc.invalidateQueries({ queryKey: ["calls"] })
            return
          } catch (e) {
            if (i === WAITS_MS.length - 1) {
              console.warn("[call] the sound could not be sent", e)
              toast.error(translate("This call couldn't be written out."))
            }
          }
        }
      })()
    }
  }, [callId, local, remote, qc])

  useEffect(() => {
    pausedRef.current = paused
    for (const r of running.current) {
      if (paused && r.state === "recording") r.pause()
      else if (!paused && r.state === "paused") r.resume()
    }
  }, [paused])
}

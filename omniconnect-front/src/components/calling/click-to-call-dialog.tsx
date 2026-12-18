"use client"

import { useState } from "react"
import { useQuery } from "@tanstack/react-query"
import Link from "next/link"
import { PhoneCall as PhoneCallIcon } from "lucide-react"
import { phoneCallsApi, phoneLinesApi } from "@/api/phone.api"
import { Button } from "@/components/ui/button"
import { Dialog } from "@/components/ui/dialog"
import { Field, Input, Select } from "@/components/ui/input"
import { useMutate } from "@/hooks/use-mutate"
import { T, useT } from "@/lib/i18n"
import { useAuthStore } from "@/store/auth-store"

/** Roles that may call from an Exotel number (owners and administrators always may). */
export const CALLER_ROLES = ["owner", "administrator", "operator", "automation_manager", "broadcast_manager"]

/** True when this member may call and the workspace has an Exotel number to call from. */
export function useCanPhoneCall(): boolean {
  const roles = useAuthStore((s) => s.roles)
  const mayCall = roles.some((r) => CALLER_ROLES.includes(r))
  const lines = useQuery({ queryKey: ["phone", "lines"], queryFn: phoneLinesApi.list, enabled: mayCall, staleTime: 60_000 })
  return mayCall && (lines.data ?? []).some((l) => l.provider === "exotel")
}

/**
 * Click-to-call through an Exotel number: Exotel rings your own phone (the number in your profile) first and, when you
 * pick up, calls the customer showing the ExoPhone. Give a contact or a chat to call them; otherwise a number is asked.
 */
export function ClickToCallDialog({ onClose, contactId, conversationId, name }: { onClose: () => void; contactId?: string; conversationId?: string; name?: string }) {
  const t = useT()
  const lines = useQuery({ queryKey: ["phone", "lines"], queryFn: phoneLinesApi.list })
  const exotel = (lines.data ?? []).filter((l) => l.provider === "exotel")
  const [lineId, setLineId] = useState("")
  const [to, setTo] = useState("")
  const chosen = lineId || exotel[0]?.id || ""
  const known = !!(contactId || conversationId)
  const call = useMutate(() => phoneCallsApi.connect({ phone_line_id: chosen, contact_id: contactId, conversation_id: conversationId, to: known ? undefined : to.trim() }), {
    success: "Calling your phone. Pick up and Exotel connects you to the customer.",
    invalidate: [["phone", "calls"], ["phone", "live"]],
    onSuccess: onClose,
  })
  return (
    <Dialog
      open
      onClose={onClose}
      title={name ? t("Call {name}", { name }) : "Call from your phone"}
      description="Exotel rings the phone number in your profile first. When you pick up, it calls the customer and shows your Exotel number."
      footer={
        <>
          <Button variant="ghost" onClick={onClose}>
            Cancel
          </Button>
          <Button loading={call.isPending} disabled={!chosen || (!known && to.trim().length < 8)} onClick={() => call.mutate()}>
            {!call.isPending && <PhoneCallIcon />} Call
          </Button>
        </>
      }
    >
      {lines.isLoading ? null : !exotel.length ? (
        <p className="text-sm text-muted">
          <T>Connect an Exotel number in Phone numbers to call from your own phone.</T>
        </p>
      ) : (
        <div className="space-y-4">
          {exotel.length > 1 && (
            <Field label="Call from" htmlFor="ctc-line">
              <Select id="ctc-line" value={chosen} onChange={(e) => setLineId(e.target.value)}>
                {exotel.map((l) => (
                  <option key={l.id} value={l.id}>
                    {l.name} ({l.number})
                  </option>
                ))}
              </Select>
            </Field>
          )}
          {!known && (
            <Field label="Number to call" htmlFor="ctc-to">
              <Input id="ctc-to" type="tel" value={to} onChange={(e) => setTo(e.target.value)} placeholder="+919812345678" autoFocus />
            </Field>
          )}
          <p className="text-xs text-muted">
            <T>No phone number in your profile yet?</T>{" "}
            <Link href="/settings/profile" className="text-primary underline-offset-2 hover:underline">
              <T>Add it in your profile</T>
            </Link>
          </p>
        </div>
      )}
    </Dialog>
  )
}

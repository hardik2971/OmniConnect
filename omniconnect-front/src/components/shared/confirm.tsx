"use client"

import { create } from "zustand"
import { Button } from "@/components/ui/button"
import { Dialog } from "@/components/ui/dialog"
import { useT } from "@/lib/i18n"

interface ConfirmOptions {
  title: string
  description?: string
  confirmLabel?: string
  danger?: boolean
}

interface ConfirmState {
  opts: ConfirmOptions | null
  resolve: ((v: boolean) => void) | null
  ask: (o: ConfirmOptions) => Promise<boolean>
  close: (v: boolean) => void
}

const useConfirmStore = create<ConfirmState>((set, get) => ({
  opts: null,
  resolve: null,
  ask: (opts) =>
    new Promise<boolean>((resolve) => {
      set({ opts, resolve })
    }),
  close: (v) => {
    get().resolve?.(v)
    set({ opts: null, resolve: null })
  },
}))

/** `const ok = await confirm({ title: "Delete tag?" , danger: true })` */
export const confirm = (o: ConfirmOptions) => useConfirmStore.getState().ask(o)

export function ConfirmHost() {
  const { opts, close } = useConfirmStore()
  const t = useT()
  return (
    <Dialog
      open={!!opts}
      onClose={() => close(false)}
      title={opts?.title}
      size="sm"
      footer={
        <>
          <Button variant="ghost" onClick={() => close(false)}>
            Cancel
          </Button>
          <Button variant={opts?.danger ? "danger" : "primary"} onClick={() => close(true)} data-autofocus>
            {opts?.confirmLabel ?? "Confirm"}
          </Button>
        </>
      }
    >
      <p className="text-sm text-muted">{t(opts?.description ?? "This can't be undone.")}</p>
    </Dialog>
  )
}

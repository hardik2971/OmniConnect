"use client"

import { useState } from "react"
import { Download } from "lucide-react"
import { toast } from "sonner"
import { Button } from "@/components/ui/button"
import { errorMessage } from "@/lib/http"
import { downloadBlob } from "@/lib/utils"

/** Downloads a CSV from the API; `filename` gets today's date. */
export function ExportButton({ fetcher, filename }: { fetcher: () => Promise<Blob>; filename: string }) {
  const [busy, setBusy] = useState(false)
  return (
    <Button
      variant="outline"
      size="sm"
      loading={busy}
      onClick={async () => {
        setBusy(true)
        try {
          downloadBlob(await fetcher(), `${filename}-${new Date().toISOString().slice(0, 10)}.csv`)
        } catch (e) {
          toast.error(errorMessage(e))
        } finally {
          setBusy(false)
        }
      }}
    >
      {!busy && <Download />} Export
    </Button>
  )
}

"use client"

import type { PhoneLine } from "@/api/phone.api"
import { CopyButton } from "@/components/shared/copy-button"
import { Dialog } from "@/components/ui/dialog"
import { T } from "@/lib/i18n"

/** The two addresses of an Exotel number and where to paste them in the Exotel App Bazaar flow. */
export function ExotelSetupDialog({ line, onClose }: { line: PhoneLine; onClose: () => void }) {
  const urls = line.exotel
  return (
    <Dialog open onClose={onClose} title="Set up incoming calls in Exotel" description={line.number} size="lg">
      {!urls ? (
        <p className="text-sm text-muted">
          <T>Only administrators can see the addresses of this number.</T>
        </p>
      ) : (
        <div className="space-y-5 text-sm">
          <ol className="list-decimal space-y-2 pl-5">
            <li>
              <T>{"In the Exotel dashboard, open App Bazaar and create a new flow."}</T>
            </li>
            <li>
              <T>{"Add a Passthru applet and paste the call details address. Make it async so callers don't wait."}</T>
            </li>
            <li>
              <T>{"Add a Connect applet after it. Set it to take the numbers to dial from a URL and paste the ring list address. Recording follows the setting of this number here."}</T>
            </li>
            <li>
              <T>{"After the Connect applet, on the branch for when the call ends and the branch for when nobody answers, add a Passthru applet with the call details address again, then a Hangup applet."}</T>
            </li>
            <li>
              <T>{"Save the flow, then link this ExoPhone to it on the ExoPhones page."}</T>
            </li>
          </ol>
          <Address label="Call details address (Passthru applet)" value={urls.passthru_url} />
          <Address label="Ring list address (Connect applet)" value={urls.connect_url} />
          <p className="text-xs text-muted">
            <T>Keep these addresses private: anyone with them can send call details for this number. Connecting the number again keeps the same addresses.</T>
          </p>
        </div>
      )}
    </Dialog>
  )
}

function Address({ label, value }: { label: string; value: string }) {
  return (
    <div className="space-y-1.5">
      <p className="font-medium">
        <T>{label}</T>
      </p>
      <div className="flex items-center gap-2">
        <code className="min-w-0 flex-1 truncate rounded-lg bg-surface-2 px-3 py-2 text-xs">{value}</code>
        <CopyButton value={value} />
      </div>
    </div>
  )
}

"use client"

import { Check, Languages } from "lucide-react"
import { Button } from "@/components/ui/button"
import { Menu } from "@/components/ui/menu"
import { usersApi } from "@/api/settings.api"
import { applyLanguage, LANGUAGES, useI18n, useT, type Language } from "@/lib/i18n"
import { cn } from "@/lib/utils"
import { useAuthStore } from "@/store/auth-store"

/** Switches the interface language here and, when signed in, on the profile. */
export function chooseLanguage(language: Language) {
  const { token, updateUser } = useAuthStore.getState()
  if (token) {
    updateUser({ language })
    usersApi.updateMe({ language }).catch(() => undefined) // this device keeps the choice either way
  }
  return applyLanguage(language, true)
}

export function LanguageMenu({ className }: { className?: string }) {
  const language = useI18n((s) => s.language)
  const t = useT()
  return (
    <div className={className}>
      <Menu
        trigger={(p) => (
          <Button variant="ghost" size="icon" aria-label={t("Language")} {...p}>
            <Languages />
          </Button>
        )}
      >
        {(Object.keys(LANGUAGES) as Language[]).map((l) => (
          <button
            key={l}
            role="menuitem"
            lang={l}
            onClick={() => void chooseLanguage(l)}
            className="flex w-full items-center gap-2.5 rounded-lg px-2.5 py-2 text-left text-sm hover:bg-surface-2"
          >
            <Check className={cn("size-4 text-primary", l !== language && "invisible")} />
            {LANGUAGES[l]}
          </button>
        ))}
      </Menu>
    </div>
  )
}

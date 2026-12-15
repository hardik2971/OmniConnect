"use client"

import { Children, cloneElement, isValidElement, useMemo, type ReactElement, type ReactNode } from "react"
import { create } from "zustand"

/**
 * Interface languages. The English text is the key: shared components (buttons, fields, headings, tables…)
 * look their texts up here, so a page is translated by adding its words to `src/locales/<language>.json`.
 * A text without a translation stays English. Keep the list equal to `User::LANGUAGES` in the API.
 */
export const LANGUAGES = { en: "English", hi: "हिन्दी", es: "Español" } as const
export type Language = keyof typeof LANGUAGES

type Texts = Record<string, string>

const LOADERS: Record<Exclude<Language, "en">, () => Promise<{ default: Texts }>> = {
  hi: () => import("@/locales/hi.json"),
  es: () => import("@/locales/es.json"),
}
const STORAGE_KEY = "omniconnect-language"

export const useI18n = create<{ language: Language; texts: Texts | null }>()(() => ({ language: "en", texts: null }))

export const isLanguage = (v: unknown): v is Language => typeof v === "string" && Object.hasOwn(LANGUAGES, v)

let wanted: Language = "en"

/** Shows the app in `language`. `remember` keeps the choice on this device. */
export async function applyLanguage(language: Language, remember = false): Promise<void> {
  wanted = language
  if (remember) {
    try {
      localStorage.setItem(STORAGE_KEY, language)
    } catch {
      /* private window: the choice lasts until the page closes */
    }
  }
  const texts = language === "en" ? null : (await LOADERS[language]()).default
  if (wanted !== language) return // another choice was made while this one loaded
  document.documentElement.lang = language
  useI18n.setState({ language, texts })
}

/** The language picked on this device, if any. */
export function rememberedLanguage(): Language | null {
  try {
    const v = localStorage.getItem(STORAGE_KEY)
    return isLanguage(v) ? v : null
  } catch {
    return null
  }
}

/** Looks a text up, keeping the spaces around it (JSX text next to an icon starts with one). */
function lookUp(texts: Texts | null, text: string): string {
  if (!texts) return text
  const key = text.trim()
  if (!key) return text
  const hit = Object.hasOwn(texts, key) ? texts[key] : undefined
  if (hit === undefined) {
    // Set this global to a new Set in the browser console to collect the texts that still need a translation.
    ;(globalThis as { __missingTexts?: Set<string> }).__missingTexts?.add(key)
    return text
  }
  return text.replace(key, () => hit)
}

function fill(text: string, values?: Record<string, string | number>): string {
  return values ? text.replace(/\{(\w+)\}/g, (all, name: string) => (name in values ? String(values[name]) : all)) : text
}

export type Translate = (text: string, values?: Record<string, string | number>) => string

export function useT(): Translate {
  const texts = useI18n((s) => s.texts)
  return useMemo(() => (text, values) => fill(lookUp(texts, text), values), [texts])
}

/** A fixed text inside a page: `<T>New campaign</T>`. */
export function T({ children }: { children: string }) {
  return useT()(children)
}

/** For code outside components (toasts). */
export const translate: Translate = (text, values) => fill(lookUp(useI18n.getState().texts, text), values)

/** Translates the plain texts in what a shared component was given; everything else stays as it is. */
export function useTn(): (node: ReactNode) => ReactNode {
  const texts = useI18n((s) => s.texts)
  return useMemo(
    () => (node) => {
      if (typeof node === "string") return lookUp(texts, node)
      if (!texts || !Array.isArray(node)) return node
      return Children.map(node, (c) => (typeof c === "string" ? lookUp(texts, c) : c))
    },
    [texts],
  )
}

/** Options of a select. One without `value` sends its own text, so that text stays. */
export function useOptionTexts(): (children: ReactNode) => ReactNode {
  const tn = useTn()
  return useMemo(() => {
    const walk = (children: ReactNode): ReactNode =>
      Children.map(children, (c) => {
        if (!isValidElement(c)) return c
        const el = c as ReactElement<{ value?: unknown; label?: string; children?: ReactNode }>
        if (el.type === "option") return el.props.value === undefined ? el : cloneElement(el, undefined, tn(el.props.children))
        if (el.type === "optgroup") return cloneElement(el, { label: tn(el.props.label) as string }, walk(el.props.children))
        return el
      })
    return walk
  }, [tn])
}

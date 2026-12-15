"use client"

import { createContext } from "react"

/** What every step on the canvas needs to know besides its own data. */
export const BuilderContext = createContext<{ visited: ReadonlySet<string>; startsWith: string }>({ visited: new Set(), startsWith: "" })

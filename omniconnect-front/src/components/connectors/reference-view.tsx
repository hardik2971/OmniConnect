"use client"

import { useMemo, useState } from "react"
import { useQuery } from "@tanstack/react-query"
import { ChevronDown, Search } from "lucide-react"
import { Badge } from "@/components/ui/badge"
import { Card } from "@/components/ui/card"
import { Input } from "@/components/ui/input"
import { Skeleton } from "@/components/ui/skeleton"
import { Tabs } from "@/components/ui/tabs"
import { CopyButton } from "@/components/shared/copy-button"
import { PageHeader } from "@/components/shared/page-header"
import { EmptyState, ErrorState } from "@/components/shared/states"
import { ConnectorsNav } from "@/components/connectors/connectors-nav"
import { env } from "@/lib/env"
import { client } from "@/lib/http"
import { T, useT } from "@/lib/i18n"
import { cn } from "@/lib/utils"

/** The parts of the OpenAPI document this page shows. */
interface Schema {
  $ref?: string
  type?: string | string[]
  format?: string
  enum?: unknown[]
  example?: unknown
  default?: unknown
  description?: string
  properties?: Record<string, Schema>
  required?: string[]
  items?: Schema
  allOf?: Schema[]
  oneOf?: Schema[]
  anyOf?: Schema[]
}
interface Param { $ref?: string; name: string; in: string; required?: boolean; description?: string; schema?: Schema }
interface Media { schema?: Schema; example?: unknown; examples?: Record<string, { value?: unknown }> }
interface Operation {
  summary?: string
  description?: string
  tags?: string[]
  parameters?: Param[]
  requestBody?: { required?: boolean; content?: Record<string, Media> }
  responses?: Record<string, { description?: string }>
}
interface Spec {
  paths: Record<string, Record<string, Operation>>
  components?: { schemas?: Record<string, Schema>; parameters?: Record<string, Param> }
}
interface Endpoint extends Operation { method: string; path: string }

const METHODS = ["get", "post", "put", "patch", "delete"]
const METHOD_STYLE: Record<string, string> = { get: "bg-info-soft text-info", post: "bg-success-soft text-success", put: "bg-warning-soft text-warning", patch: "bg-warning-soft text-warning", delete: "bg-danger-soft text-danger" }

function schemaOf(s: Schema | undefined, spec: Spec): Schema | undefined {
  if (!s) return undefined
  if (s.$ref) return schemaOf(spec.components?.schemas?.[s.$ref.split("/").pop() ?? ""], spec)
  if (s.allOf) {
    const all = s.allOf.map((x) => schemaOf(x, spec) ?? {})
    return { ...s, type: "object", properties: Object.assign({}, s.properties, ...all.map((x) => x.properties ?? {})), required: [...(s.required ?? []), ...all.flatMap((x) => x.required ?? [])] }
  }
  const option = s.oneOf?.[0] ?? s.anyOf?.[0]
  return option ? { ...s, ...schemaOf(option, spec) } : s
}

function sample(raw: Schema | undefined, spec: Spec, depth = 0): unknown {
  const s = schemaOf(raw, spec)
  if (!s || depth > 5) return null
  if (s.example !== undefined) return s.example
  if (s.default !== undefined) return s.default
  if (s.enum) return s.enum[0]
  if (s.properties) return Object.fromEntries(Object.entries(s.properties).map(([k, v]) => [k, sample(v, spec, depth + 1)]))
  const type = Array.isArray(s.type) ? s.type[0] : s.type
  if (type === "array") return [sample(s.items, spec, depth + 1)]
  if (type === "object") return {}
  if (type === "integer" || type === "number") return 1
  if (type === "boolean") return true
  return s.format === "date-time" ? "2026-01-15T10:00:00Z" : s.format === "uuid" ? "00000000-0000-0000-0000-000000000000" : "string"
}

function snippets(e: Endpoint, base: string, body: unknown, json: boolean): Record<string, string> {
  const url = `${base}${e.path}`
  const method = e.method.toUpperCase()
  const text = body === undefined ? null : JSON.stringify(body, null, 2)
  const quoted = text?.replace(/'/g, "'\\''")
  return {
    cURL: [`curl -X ${method} "${url}"`, `  -H "Authorization: Bearer YOUR_TOKEN"`, ...(json && quoted ? [`  -H "Content-Type: application/json"`, `  -d '${quoted}'`] : [])].join(" \\\n"),
    JavaScript: `const res = await fetch("${url}", {\n  method: "${method}",\n  headers: {\n    Authorization: "Bearer YOUR_TOKEN",${json && text ? `\n    "Content-Type": "application/json",` : ""}\n  },${json && text ? `\n  body: JSON.stringify(${text.replace(/\n/g, "\n  ")}),` : ""}\n})\nconst data = await res.json()`,
    Python: `import json, requests\n\nres = requests.${e.method}(\n    "${url}",\n    headers={"Authorization": "Bearer YOUR_TOKEN"},${json && text ? `\n    json=json.loads("""${text}"""),` : ""}\n)\nprint(res.json())`,
    PHP: [
      "<?php",
      "",
      ...(json && text ? ["$body = <<<'JSON'", text, "JSON;", ""] : []),
      `$ch = curl_init("${url}");`,
      "curl_setopt_array($ch, [",
      `    CURLOPT_CUSTOMREQUEST => "${method}",`,
      "    CURLOPT_RETURNTRANSFER => true,",
      "    CURLOPT_HTTPHEADER => [",
      '        "Authorization: Bearer YOUR_TOKEN",',
      ...(json && text ? ['        "Content-Type: application/json",'] : []),
      "    ],",
      ...(json && text ? ["    CURLOPT_POSTFIELDS => $body,"] : []),
      "]);",
      "$data = json_decode(curl_exec($ch), true);",
      "curl_close($ch);",
      "print_r($data);",
    ].join("\n"),
  }
}

function Code({ children }: { children: string }) {
  return (
    <div className="relative">
      <pre className="scrollbar-thin max-h-96 overflow-auto rounded-xl bg-surface-2 p-4 pr-24 font-mono text-xs leading-relaxed">{children}</pre>
      <div className="absolute right-2 top-2">
        <CopyButton value={children} />
      </div>
    </div>
  )
}

function EndpointRow({ endpoint: e, spec, base }: { endpoint: Endpoint; spec: Spec; base: string }) {
  const t = useT()
  const [open, setOpen] = useState(false)
  const [lang, setLang] = useState("cURL")
  const media = e.requestBody?.content?.["application/json"]
  const other = Object.keys(e.requestBody?.content ?? {}).find((k) => k !== "application/json")
  const schema = schemaOf(media?.schema ?? (other ? e.requestBody?.content?.[other]?.schema : undefined), spec)
  const params = (e.parameters ?? []).map((p) => (p.$ref ? (spec.components?.parameters?.[p.$ref.split("/").pop() ?? ""] ?? p) : p)).filter((p) => p.name)
  const code = useMemo(() => {
    if (!open) return null
    const body = media ? (media.example ?? Object.values(media.examples ?? {})[0]?.value ?? sample(media.schema, spec)) : undefined
    return snippets(e, base, body, !!media)
  }, [open, media, e, base, spec])
  const fields = [
    ...params.map((p) => ({ name: p.name, where: p.in, required: p.required, type: p.schema?.type, description: p.description })),
    ...Object.entries(schema?.properties ?? {}).map(([name, raw]) => {
      const s = schemaOf(raw, spec)
      return { name, where: "body", required: schema?.required?.includes(name), type: s?.type, description: raw.description ?? s?.description ?? (s?.enum ? `One of ${s.enum.join(", ")}` : undefined) }
    }),
  ]
  return (
    <li>
      <button type="button" aria-expanded={open} onClick={() => setOpen(!open)} className="flex w-full items-center gap-3 px-4 py-3 text-left hover:bg-surface-2/60">
        <span className={cn("w-16 shrink-0 rounded-md py-0.5 text-center font-mono text-xs font-semibold uppercase", METHOD_STYLE[e.method])}>{e.method}</span>
        <span className="min-w-0 flex-1">
          <span className="block truncate font-mono text-[13px]">{e.path}</span>
          {e.summary && <span className="block truncate text-xs text-muted">{e.summary}</span>}
        </span>
        <ChevronDown className={cn("size-4 shrink-0 text-muted transition-transform", open && "rotate-180")} />
      </button>
      {open && (
        <div className="space-y-4 border-t border-border px-4 py-4">
          {e.description && <p className="whitespace-pre-line text-sm text-muted">{e.description}</p>}
          {fields.length > 0 && (
            <div className="scrollbar-thin overflow-x-auto">
              <table className="w-full min-w-[520px] text-left text-[13px]">
                <thead>
                  <tr className="border-b border-border text-xs text-muted">
                    <th className="py-1.5 pr-4 font-medium"><T>Field</T></th>
                    <th className="py-1.5 pr-4 font-medium"><T>In</T></th>
                    <th className="py-1.5 pr-4 font-medium"><T>Type</T></th>
                    <th className="py-1.5 font-medium"><T>Description</T></th>
                  </tr>
                </thead>
                <tbody>
                  {fields.map((f) => (
                    <tr key={`${f.where}-${f.name}`} className="border-b border-border align-top last:border-0">
                      <td className="py-2 pr-4 font-mono text-xs">
                        {f.name}
                        {f.required && <Badge tone="warning" className="ml-2 font-sans"><T>Required</T></Badge>}
                      </td>
                      <td className="py-2 pr-4 text-muted">{f.where}</td>
                      <td className="py-2 pr-4 text-muted">{Array.isArray(f.type) ? f.type.join(" or ") : (f.type ?? "any")}</td>
                      <td className="py-2 text-muted">{f.description}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
          {other && !media && <p className="text-sm text-muted">{t("Send the body as {type}.", { type: other })}</p>}
          {code && (
            <div className="space-y-2">
              <Tabs size="sm" value={lang} onChange={setLang} items={Object.keys(code).map((k) => ({ value: k, label: k }))} />
              <Code>{code[lang]}</Code>
            </div>
          )}
          {e.responses && (
            <ul className="space-y-1 text-[13px]">
              {Object.entries(e.responses).map(([status, r]) => (
                <li key={status} className="flex gap-3">
                  <span className="w-10 font-mono text-xs leading-5">{status}</span>
                  <span className="text-muted">{r.description}</span>
                </li>
              ))}
            </ul>
          )}
        </div>
      )}
    </li>
  )
}

/** Reference for the public API, built from the API's own OpenAPI document. */
export function ReferenceView() {
  const base = `${env.apiUrl}/public`
  const [search, setSearch] = useState("")
  const spec = useQuery({ queryKey: ["openapi"], queryFn: async () => (await client.get<Spec>("/public/openapi.json")).data, staleTime: Infinity })
  const groups = useMemo(() => {
    const term = search.trim().toLowerCase()
    const out = new Map<string, Endpoint[]>()
    for (const [path, ops] of Object.entries(spec.data?.paths ?? {}))
      for (const method of METHODS) {
        const op = ops[method]
        if (!op || (term && !`${method} ${path} ${op.summary ?? ""}`.toLowerCase().includes(term))) continue
        const tag = op.tags?.[0] ?? "Other"
        out.set(tag, [...(out.get(tag) ?? []), { ...op, method, path }])
      }
    return [...out]
  }, [spec.data, search])

  return (
    <>
      <PageHeader title="API reference" description="Every endpoint your API tokens can call, with code you can copy." />
      <ConnectorsNav />
      <Card className="mb-5 flex flex-col gap-3 p-4 sm:flex-row sm:items-center">
        <div className="min-w-0 flex-1">
          <p className="text-sm font-medium"><T>Base URL</T></p>
          <p className="truncate font-mono text-xs text-muted">{base}</p>
        </div>
        <Input icon={<Search />} value={search} onChange={(e) => setSearch(e.target.value)} placeholder="Search endpoints" aria-label="Search endpoints" className="h-9 sm:w-64" />
        <CopyButton value={base} label="Copy URL" />
      </Card>
      {spec.error ? (
        <ErrorState error={spec.error} onRetry={() => spec.refetch()} />
      ) : !spec.data ? (
        <Skeleton className="h-96 rounded-[var(--radius-lg)]" />
      ) : groups.length === 0 ? (
        <EmptyState icon={<Search />} title="No endpoints match" description="Try a shorter word, such as “contacts”." />
      ) : (
        <div className="space-y-6">
          {groups.map(([tag, endpoints]) => (
            <section key={tag}>
              <h2 className="mb-2 text-base font-semibold">{tag}</h2>
              <Card>
                <ul className="divide-y divide-border">
                  {endpoints.map((e) => (
                    <EndpointRow key={`${e.method} ${e.path}`} endpoint={e} spec={spec.data} base={base} />
                  ))}
                </ul>
              </Card>
            </section>
          ))}
        </div>
      )}
    </>
  )
}

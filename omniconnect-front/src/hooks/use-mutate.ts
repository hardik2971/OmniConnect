"use client"

import { useMutation, useQueryClient, type QueryKey } from "@tanstack/react-query"
import { toast } from "sonner"
import { errorMessage } from "@/lib/http"
import { translate } from "@/lib/i18n"

/** Mutation that toasts success/failure and invalidates the given query keys. */
export function useMutate<TVars, TData = unknown>(
  fn: (vars: TVars) => Promise<TData>,
  opts: { success?: string | ((d: TData) => string); invalidate?: QueryKey[]; onSuccess?: (d: TData, v: TVars) => void; silent?: boolean } = {},
) {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: fn,
    onSuccess: (data, vars) => {
      opts.invalidate?.forEach((k) => qc.invalidateQueries({ queryKey: k }))
      if (opts.success) toast.success(translate(typeof opts.success === "function" ? opts.success(data) : opts.success))
      opts.onSuccess?.(data, vars)
    },
    onError: (e) => {
      if (!opts.silent) toast.error(errorMessage(e))
    },
  })
}

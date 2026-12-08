import { redirect } from "next/navigation"

/** The proxy sends `/` to the member's home; this is the no-proxy fallback. */
export default function Home() {
  redirect("/dashboard")
}

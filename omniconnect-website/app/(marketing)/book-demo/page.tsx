import { permanentRedirect } from "next/navigation";

/** Legacy alias kept for old links; canonical URL is /book-a-demo. */
export default function BookDemoAlias() {
  permanentRedirect("/book-a-demo");
}

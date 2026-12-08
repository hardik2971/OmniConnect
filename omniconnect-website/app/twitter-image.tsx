import { ImageResponse } from "next/og";

export const alt = "OmniConnect: the WhatsApp Business platform for sales, marketing and support";
export const size = { width: 1200, height: 630 };
export const contentType = "image/png";

/** Default Open Graph card, generated at build time. */
export default function OpengraphImage() {
  return new ImageResponse(
    (
      <div
        style={{
          width: "100%",
          height: "100%",
          display: "flex",
          flexDirection: "column",
          justifyContent: "space-between",
          padding: 72,
          background: "radial-gradient(circle at 85% 0%, #10a37f 0%, #052b26 55%)",
          color: "white",
          fontFamily: "sans-serif",
        }}
      >
        <div style={{ display: "flex", alignItems: "center", gap: 18 }}>
          <div style={{ width: 56, height: 56, borderRadius: "28px 28px 28px 8px", background: "#2fc596", display: "flex" }} />
          <div style={{ fontSize: 40, fontWeight: 700 }}>OmniConnect</div>
        </div>
        <div style={{ display: "flex", flexDirection: "column" }}>
          <div style={{ fontSize: 68, fontWeight: 700, lineHeight: 1.05, maxWidth: 950, letterSpacing: -2 }}>
            Sell, support and grow in the chat your customers already open.
          </div>
          <div style={{ marginTop: 28, fontSize: 28, color: "rgba(255,255,255,0.75)" }}>
            Team inbox, campaigns, chatbots, calling and payments on WhatsApp
          </div>
        </div>
      </div>
    ),
    size,
  );
}

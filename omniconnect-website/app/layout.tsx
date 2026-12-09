import type { Metadata, Viewport } from "next";
import { Bricolage_Grotesque, Instrument_Sans } from "next/font/google";
import { site } from "@/lib/site";
import { MotionProvider } from "@/components/ui/motion-provider";
import { ConsentManager } from "@/components/consent/consent-manager";
import "./globals.css";

const display = Bricolage_Grotesque({
  variable: "--font-bricolage",
  subsets: ["latin"],
  display: "swap",
});

const body = Instrument_Sans({
  variable: "--font-instrument",
  subsets: ["latin"],
  display: "swap",
});

export const metadata: Metadata = {
  metadataBase: new URL(site.url),
  title: {
    default: `${site.name}: WhatsApp Business platform for sales, marketing and support`,
    template: `%s | ${site.name}`,
  },
  description: site.description,
  applicationName: site.name,
  keywords: [
    "WhatsApp Business API",
    "WhatsApp team inbox",
    "WhatsApp chatbot",
    "WhatsApp marketing",
    "WhatsApp Business calling",
    "WhatsApp broadcast",
    "WhatsApp CRM",
  ],
  openGraph: {
    siteName: site.name,
    type: "website",
    locale: "en_IN",
  },
  twitter: { card: "summary_large_image" },
  icons: { icon: "/logo.svg" },
};

export const viewport: Viewport = {
  themeColor: "#052b26",
  width: "device-width",
  initialScale: 1,
};

export default function RootLayout({ children }: LayoutProps<"/">) {
  return (
    <html lang="en-IN" className={`${display.variable} ${body.variable} antialiased`}>
      <body className="min-h-dvh">
        <MotionProvider>
          {children}
          <ConsentManager />
        </MotionProvider>
      </body>
    </html>
  );
}

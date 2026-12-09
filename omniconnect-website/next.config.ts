import type { NextConfig } from "next";

const nextConfig: NextConfig = {
  /* config options here */
  cacheComponents: true,
  partialPrefetching: true,
  turbopack: {
    rules: {
      "*.css": {
        loaders: ["@tailwindcss/turbopack"],
        as: "*.css",
      },
    },
  },
  /**
   * Config redirects run in the router before any page renders, so they are
   * unaffected by `cacheComponents`. All are permanent (308).
   */
  async redirects() {
    return [
      // Legacy paths
      { source: "/terms", destination: "/legal/terms", permanent: true },
      { source: "/privacy", destination: "/legal/privacy", permanent: true },
      { source: "/contact", destination: "/contact-sales", permanent: true },
      { source: "/careers", destination: "/about", permanent: true },
      // Retired feature pages (capabilities the platform does not offer)
      { source: "/features/instagram-automation", destination: "/features", permanent: true },
      { source: "/features/click-to-whatsapp-ads", destination: "/features", permanent: true },
      // Retired integration pages (integrations the platform does not offer)
      ...["woocommerce", "salesforce", "zoho-crm", "stripe", "google-calendar", "zapier", "make", "meta-ads", "instagram", "freshdesk", "zendesk"].map(
        (slug) => ({ source: `/integrations/${slug}`, destination: "/integrations/library", permanent: true }),
      ),
      // Retired blog post about a feature the platform does not offer
      { source: "/resources/blog/click-to-whatsapp-ads-guide", destination: "/resources/blog", permanent: true },
    ];
  },
};

export default nextConfig;

/**
 * Page transition: templates re-mount on navigation, so this CSS-only
 * entrance plays for every route change without shipping client JS.
 * Disabled for reduced-motion users by the global media query.
 */
export default function MarketingTemplate({ children }: { children: React.ReactNode }) {
  return (
    <main id="main" className="animate-page-in">
      {children}
    </main>
  );
}

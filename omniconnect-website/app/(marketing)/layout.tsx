import { Header } from "@/components/layout/header";
import { Footer } from "@/components/layout/footer";
import { JsonLd } from "@/components/ui/json-ld";
import { organizationLd, websiteLd } from "@/lib/seo";

export default function MarketingLayout({ children }: LayoutProps<"/">) {
  return (
    <>
      <JsonLd data={[organizationLd(), websiteLd()]} />
      <Header />
      {children}
      <Footer />
    </>
  );
}

import Image from "next/image";
import Link from "next/link";
import { formatDate, type BlogPost } from "@/content/blog";
import { cn } from "@/lib/utils";

export function BlogCard({ post, featured = false, priority = false }: { post: BlogPost; featured?: boolean; priority?: boolean }) {
  return (
    <article className={cn("group h-full", featured && "lg:col-span-2")}>
      <Link href={`/resources/blog/${post.slug}`} className={cn("flex h-full flex-col", featured && "lg:grid lg:grid-cols-[1.2fr_1fr] lg:gap-10")}>
        <div className="bubble relative aspect-[1200/630] overflow-hidden bg-lagoon-900">
          <Image
            src={`/blog/${post.slug}.svg`}
            alt=""
            fill
            priority={priority}
            sizes={featured ? "(min-width: 1024px) 50vw, 100vw" : "(min-width: 1024px) 33vw, (min-width: 640px) 50vw, 100vw"}
            className="object-cover transition-transform duration-700 group-hover:scale-[1.03]"
          />
        </div>
        <div className={cn("flex flex-1 flex-col pt-5", featured && "lg:justify-center lg:pt-0")}>
          <p className="text-sm text-muted">
            <span className="font-semibold text-brand-600">{post.category}</span>
            <span aria-hidden className="mx-2 text-line">|</span>
            <time dateTime={post.date}>{formatDate(post.date)}</time>
          </p>
          <h2 className={cn("mt-3 font-semibold leading-tight group-hover:text-brand-600", featured ? "text-3xl sm:text-4xl" : "text-xl")}>{post.title}</h2>
          <p className="mt-3 leading-relaxed text-muted">{post.excerpt}</p>
          <p className="mt-auto pt-4 text-sm text-muted">
            {post.author.name}, {post.readTime}
          </p>
        </div>
      </Link>
    </article>
  );
}

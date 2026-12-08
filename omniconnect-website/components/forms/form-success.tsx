import { motion } from "framer-motion";
import { DoubleTick } from "@/components/ui/icons";

export function FormSuccess({ title, body }: { title: string; body: string }) {
  return (
    <motion.div
      role="status"
      initial={{ opacity: 0, scale: 0.96 }}
      animate={{ opacity: 1, scale: 1 }}
      transition={{ duration: 0.4, ease: [0.22, 1, 0.36, 1] }}
      className="bubble flex flex-col items-start border border-brand-100 bg-brand-50 p-8"
    >
      <span className="flex size-12 items-center justify-center rounded-full bg-brand-500 text-white">
        <DoubleTick className="h-4 w-6" />
      </span>
      <h2 className="mt-5 text-2xl font-semibold">{title}</h2>
      <p className="mt-2 leading-relaxed text-muted">{body}</p>
    </motion.div>
  );
}

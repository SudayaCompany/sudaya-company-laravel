import { Head, Link } from "@inertiajs/react";
import { CheckIcon, SearchXIcon, StarIcon } from "lucide-react";
import { useState } from "react";

import { Brand } from "@/components/brand";
import { EmptyState } from "@/components/empty-state";
import { Button, buttonVariants } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Textarea } from "@/components/ui/textarea";
import { usePost } from "@/hooks/use-post";
import { cn } from "@/lib/utils";

/** Halaman QR ulasan outlet: pelanggan memberi bintang + komentar tanpa pesanan. */
export default function FeedbackPage({ outlet }: { outlet: { code: string; name: string } | null }) {
  const [rating, setRating] = useState(0);
  const [comment, setComment] = useState("");
  const [name, setName] = useState("");
  const [done, setDone] = useState(false);
  const { pending, post } = usePost();

  return (
    <div className="mx-auto flex w-full max-w-lg flex-1 flex-col gap-6 px-4 py-6">
      <Head title="Beri ulasan" />
      <header className="flex flex-col items-center gap-1 text-center">
        <Brand className="text-2xl" />
        {outlet ? <p className="text-sm text-muted-foreground">{outlet.name}</p> : null}
      </header>

      {!outlet ? (
        <EmptyState icon={SearchXIcon} title="Outlet tidak ditemukan" description="Pindai ulang QR ulasan di outlet." />
      ) : done ? (
        <section className="flex flex-col items-center gap-3 rounded-3xl border p-6 text-center" data-testid="feedback-done">
          <span className="flex size-12 items-center justify-center rounded-full bg-brand text-brand-foreground">
            <CheckIcon aria-hidden />
          </span>
          <p className="text-lg font-semibold">Terima kasih atas ulasannya!</p>
          <p className="text-sm text-muted-foreground">Masukanmu langsung dibaca tim {outlet.name}.</p>
          <Link href="/" className={cn(buttonVariants({ variant: "brand" }), "mt-2 min-h-11 rounded-full px-5")}>
            Kembali ke beranda
          </Link>
        </section>
      ) : (
        <form
          className="flex flex-col gap-4 rounded-3xl border p-5 text-sm"
          data-testid="feedback-form"
          onSubmit={(e) => {
            e.preventDefault();
            post(
              "/feedback",
              {
                outlet: outlet.code,
                rating: String(rating),
                comment,
                name,
              },
              (flash) => {
                if (flash.success) setDone(true);
              },
            );
          }}
        >
          <h1 className="text-lg font-semibold">Bagaimana pengalamanmu?</h1>
          <div role="radiogroup" aria-label="Nilai" className="flex gap-1">
            {[1, 2, 3, 4, 5].map((n) => (
              <button
                key={n}
                type="button"
                role="radio"
                aria-checked={rating === n}
                aria-label={`${n} bintang`}
                onClick={() => setRating(n)}
                className="flex size-11 items-center justify-center rounded-full focus-visible:ring-3 focus-visible:ring-ring/50 focus-visible:outline-none"
              >
                <StarIcon className={cn("size-8", n <= rating ? "fill-brand text-brand" : "text-muted-foreground")} />
              </button>
            ))}
          </div>
          <Textarea
            aria-label="Komentar (opsional)"
            placeholder="Ceritakan pengalamanmu: rasa, pelayanan, tempat (opsional)"
            maxLength={500}
            value={comment}
            onChange={(e) => setComment(e.target.value)}
          />
          <Input aria-label="Nama (opsional)" placeholder="Nama (opsional)" maxLength={80} value={name} onChange={(e) => setName(e.target.value)} />
          <Button type="submit" className="min-h-11 rounded-full" disabled={rating === 0 || pending}>
            Kirim ulasan
          </Button>
        </form>
      )}
    </div>
  );
}

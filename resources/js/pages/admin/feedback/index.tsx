import { Head, Link, router } from "@inertiajs/react";
import { QrCodeIcon, StarIcon } from "lucide-react";
import { useState } from "react";

import { EmptyState } from "@/components/empty-state";
import { PageHeader } from "@/components/page-header";
import { Badge } from "@/components/ui/badge";
import { buttonVariants } from "@/components/ui/button";
import { NativeSelect, NativeSelectOption } from "@/components/ui/native-select";
import { AdminLayout } from "@/layouts/admin-layout";
import { cn } from "@/lib/utils";

type Feedback = {
  id: string;
  orderNumber: string | null;
  name: string;
  rating: number;
  comment: string | null;
  source: "order" | "qr";
  at: string;
};
type Props = {
  outlets: { id: string; name: string }[];
  outlet: { id: string; code: string; name: string; timezone: string };
  feedback: {
    count: number;
    average: number | null;
    stars: number[];
    recent: Feedback[];
  };
};

/** Ulasan pelanggan dari halaman status pesanan dan QR ulasan outlet. */
export default function FeedbackAdminPage({ outlets, outlet, feedback }: Props) {
  const [only, setOnly] = useState(0);
  const date = new Intl.DateTimeFormat("id-ID", {
    day: "numeric",
    month: "short",
    year: "numeric",
    hour: "2-digit",
    minute: "2-digit",
    timeZone: outlet.timezone,
  });
  const shown = only === 0 ? feedback.recent : feedback.recent.filter((f) => f.rating === only);

  return (
    <AdminLayout>
      <Head title="Ulasan pelanggan" />
      <PageHeader title="Ulasan pelanggan" description={`${outlet.name} · dari halaman status pesanan dan QR ulasan`}>
        {outlets.length > 1 ? (
          <NativeSelect
            aria-label="Outlet"
            value={outlet.id}
            onChange={(e) =>
              router.get("/admin/feedback", {
                outlet: e.target.value,
              })
            }
          >
            {outlets.map((o) => (
              <NativeSelectOption key={o.id} value={o.id}>
                {o.name}
              </NativeSelectOption>
            ))}
          </NativeSelect>
        ) : null}
        <Link href={`/admin/feedback/qr?outlet=${outlet.id}`} className={buttonVariants({ variant: "outline" })}>
          <QrCodeIcon aria-hidden /> QR ulasan
        </Link>
      </PageHeader>

      <div className="grid gap-3 sm:grid-cols-[auto_1fr]">
        <div className="flex flex-col gap-1 rounded-xl bg-card p-4 ring-1 ring-foreground/10 sm:p-5">
          <p className="text-sm text-muted-foreground">Rata-rata</p>
          <p className="text-3xl font-semibold tracking-tight">{feedback.average === null ? "–" : `${feedback.average.toLocaleString("id-ID")} / 5`}</p>
          <p className="text-sm text-muted-foreground">{feedback.count.toLocaleString("id-ID")} ulasan</p>
        </div>
        <div className="flex flex-col gap-1.5 rounded-xl bg-card p-4 ring-1 ring-foreground/10 sm:p-5">
          {[5, 4, 3, 2, 1].map((n) => {
            const total = feedback.stars[n - 1] ?? 0;
            return (
              <button
                key={n}
                type="button"
                aria-pressed={only === n}
                onClick={() => setOnly(only === n ? 0 : n)}
                className={cn("flex min-h-8 items-center gap-2 rounded-md px-1 text-sm hover:bg-muted", only === n && "bg-muted font-semibold")}
              >
                <span className="w-10 shrink-0 text-left">{n} ★</span>
                <span className="h-2 flex-1 overflow-hidden rounded-full bg-muted">
                  <span
                    className="block h-full rounded-full bg-brand"
                    style={{
                      width: feedback.count ? `${(total / feedback.count) * 100}%` : 0,
                    }}
                  />
                </span>
                <span className="w-10 shrink-0 text-right tabular-nums">{total.toLocaleString("id-ID")}</span>
              </button>
            );
          })}
        </div>
      </div>

      {shown.length === 0 ? (
        <EmptyState
          icon={StarIcon}
          title={only ? `Belum ada ulasan ${only} bintang` : "Belum ada ulasan"}
          description="Pelanggan memberi ulasan dari halaman status setelah pesanan selesai, atau dengan memindai QR ulasan."
        />
      ) : (
        <ul className="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
          {shown.map((f) => (
            <li key={f.id} className="flex flex-col gap-1.5 rounded-xl border bg-card p-4 text-sm">
              <div className="flex items-center justify-between gap-2">
                <p className="flex gap-0.5" aria-label={`${f.rating} dari 5 bintang`}>
                  {[1, 2, 3, 4, 5].map((n) => (
                    <StarIcon key={n} aria-hidden className={cn("size-4", n <= f.rating ? "fill-brand text-brand" : "text-muted-foreground")} />
                  ))}
                </p>
                <Badge variant={f.source === "qr" ? "secondary" : "outline"}>{f.source === "qr" ? "QR ulasan" : "Pesanan"}</Badge>
              </div>
              {f.comment ? <p className="break-words">“{f.comment}”</p> : <p className="text-muted-foreground italic">Tanpa komentar</p>}
              <p className="text-xs text-muted-foreground">
                {f.name}
                {f.orderNumber ? ` · ${f.orderNumber}` : ""} · {date.format(new Date(f.at))}
              </p>
            </li>
          ))}
        </ul>
      )}
      {feedback.count > feedback.recent.length ? <p className="text-xs text-muted-foreground">Menampilkan {feedback.recent.length} ulasan terbaru.</p> : null}
    </AdminLayout>
  );
}

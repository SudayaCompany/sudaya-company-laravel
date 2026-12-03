import { Head, Link, useForm } from "@inertiajs/react";
import { CheckIcon, ClockIcon, CoffeeIcon, FileTextIcon, SearchXIcon, StarIcon, XCircleIcon } from "lucide-react";
import qrcode from "qrcode-generator";
import { useEffect, useRef, useState } from "react";

import { Brand } from "@/components/brand";
import { EmptyState } from "@/components/empty-state";
import { Button, buttonVariants } from "@/components/ui/button";
import { Textarea } from "@/components/ui/textarea";
import { CustomRequestRow } from "@/components/orders/order-parts";
import { useRealtimeRefresh } from "@/hooks/use-realtime-refresh";
import { formatPriceDelta, formatRupiah } from "@/lib/format";
import {
  customerStatusLabel,
  ORDER_TYPE_LABELS,
  PAYMENT_STATUS_LABELS,
  type CustomRequest,
  type OrderLine,
  type OrderStatus,
  type OrderType,
  type PaymentStatus,
} from "@/lib/orders";
import { showSystemNotification } from "@/lib/push";
import { whatsappProofLink } from "@/lib/whatsapp";
import { cn } from "@/lib/utils";

type GuestOrder = {
  id: string;
  reference: string;
  orderNumber: string | null;
  status: OrderStatus;
  paymentStatus: PaymentStatus;
  channel: string;
  type: OrderType;
  tableNumber: string | null;
  customerName: string | null;
  total: number;
  createdAt: string;
  expiresAt: string | null;
  outletName: string;
  outletCode: string;
  timezone: string;
  paymentMethod: string | null;
  subtotal?: number;
  payOnDelivery?: boolean;
  /** Meja rapat: invoice langsung terbit, dibayar setelah rapat. */
  meeting?: boolean;
  locationNote?: string | null;
  qrisImageUrl?: string | null;
  /** QRIS dengan nominal pesanan sudah terisi (dibuat dari QRIS statis outlet). */
  qrisPayload?: string | null;
  /** APIQris: yang harus dibayar (total + kode unik); lunas terdeteksi otomatis. */
  qrisAmount?: number | null;
  qrisAuto?: boolean;
  /** WhatsApp Sudaya (format 628…) untuk kirim bukti bayar QRIS. */
  proofWhatsapp?: string | null;
  lines: OrderLine[];
  /** Permintaan di luar menu: harganya diisi kasir dulu, baru bisa dibayar. */
  customRequest?: CustomRequest | null;
  topic: string;
  /** Ulasan pelanggan (sekali per pesanan, setelah selesai). */
  feedback?: { rating: number; comment: string | null } | null;
};

/** Gambar QR (GIF data URL) dari isi QRIS: tampil dan bisa disimpan ke galeri. */
function qrDataUrl(payload: string) {
  const qr = qrcode(0, "M");
  qr.addData(payload);
  qr.make();
  return qr.createDataURL(8, 4);
}

const STEPS: { status: OrderStatus[]; label: string }[] = [
  { status: ["queued", "paid"], label: "Diterima" },
  { status: ["preparing"], label: "Dibuat" },
  { status: ["ready"], label: "Siap" },
  { status: ["completed"], label: "Selesai" },
];

export default function OrderStatusPage({ order }: { order: GuestOrder | null }) {
  return (
    <div className="mx-auto flex w-full max-w-lg flex-1 flex-col gap-6 px-4 py-6">
      <Head title="Status pesanan">
        <meta name="robots" content="noindex, nofollow" />
      </Head>
      <Link href="/" className="w-fit rounded-md text-lg focus-visible:ring-3 focus-visible:ring-ring/50 focus-visible:outline-none">
        <Brand />
      </Link>
      {order ? (
        <OrderStatusView order={order} />
      ) : (
        <EmptyState
          icon={SearchXIcon}
          title="Pesanan tidak ditemukan"
          description="Status hanya bisa dibuka dari perangkat yang dipakai saat memesan. Tanyakan ke kasir bila perlu bantuan."
        />
      )}
    </div>
  );
}

function OrderStatusView({ order }: { order: GuestOrder }) {
  const unpaid = order.status === "pending_payment";
  const expired = order.status === "cancelled" && order.paymentStatus === "expired";
  const cancelled = order.status === "cancelled" || order.status === "refunded";
  const finished = order.status === "completed" || cancelled;
  const stepIndex = STEPS.findIndex((s) => s.status.includes(order.status));
  const timeFormat = new Intl.DateTimeFormat("id-ID", { timeStyle: "short", dateStyle: "medium", timeZone: order.timezone });
  const deadline = new Intl.DateTimeFormat("id-ID", { timeStyle: "short", timeZone: order.timezone });

  // Realtime selama pesanan belum selesai; polling 15 detik bila Realtime tidak tersambung.
  const connection = useRealtimeRefresh(finished ? null : order.topic, ["order"], 15_000);
  const ready = order.status === "ready";
  const deskDelivery = order.type === "dine_in" && !!order.tableNumber;
  // Bayar saat diantar: pesanan langsung dibuat, uang tunai diberikan saat diantar.
  const payLater = !!order.payOnDelivery && order.paymentStatus === "pending" && !cancelled;
  const meetingBill = payLater && !!order.meeting;
  // Permintaan di luar menu belum diberi harga kasir: total belum final, jadi belum bisa dibayar.
  const requestPending = order.customRequest?.status === "pending" && !cancelled;
  useReadyAlert(order.status, deskDelivery, order.locationNote ?? null, payLater && !meetingBill ? formatRupiah(order.total) : null);

  return (
    <>
      {ready ? (
        <div role="status" className="flex flex-col gap-1 rounded-3xl bg-success p-5 text-success-foreground" data-testid="ready-banner">
          <p className="text-xl font-bold">{deskDelivery ? "Pesanan sedang diantar!" : "Pesanan Anda sudah siap!"}</p>
          <p className="text-sm">
            {deskDelivery ? `Pesananmu sedang diantar${order.locationNote ? ` ke ${order.locationNote}` : " ke meja Anda"}.` : "Silakan ambil di counter."}
            {meetingBill ? " Tagihan dibayar setelah rapat." : payLater ? ` Siapkan uang tunai ${formatRupiah(order.total)}.` : ""}
          </p>
        </div>
      ) : null}
      {!finished ? <NotifyToggle /> : null}
      <section
        data-realtime={finished ? "idle" : connection}
        className={cn("flex flex-col gap-5 rounded-3xl p-6", cancelled ? "bg-destructive/10" : unpaid ? "bg-brand/10" : "bg-espresso text-white")}
      >
        {/* flex-wrap: di HP sempit badge turun ke baris berikutnya, nomor antrean tidak terpotong. */}
        <div className="flex flex-wrap items-start justify-between gap-3">
          <div>
            <p className={cn("text-sm", unpaid || cancelled ? "text-muted-foreground" : "text-neutral-400")}>{order.orderNumber ? "Nomor antrean" : "Kode pesanan"}</p>
            <p className="font-mono text-5xl font-bold tracking-wider whitespace-nowrap">{order.orderNumber ?? order.reference}</p>
          </div>
          <span
            className={cn(
              "inline-flex items-center gap-1.5 rounded-full px-3 py-1 text-sm font-semibold",
              cancelled ? "bg-destructive text-white" : unpaid ? "bg-brand text-brand-foreground" : "bg-success text-success-foreground",
            )}
          >
            {cancelled ? <XCircleIcon className="size-4" /> : unpaid ? <ClockIcon className="size-4" /> : <CoffeeIcon className="size-4" />}
            {customerStatusLabel(order.status, deskDelivery)}
          </span>
        </div>

        {unpaid ? (
          <div className="flex flex-col gap-2">
            {requestPending ? (
              <p className="rounded-2xl bg-white/60 px-4 py-3 text-sm" data-testid="request-pending">
                Kasir sedang menghitung harga permintaanmu (“{order.customRequest?.text}”). Total final dan cara bayar muncul di sini begitu harganya diisi; tunggu
                sebentar, halaman ini berubah sendiri.
              </p>
            ) : order.qrisPayload || order.qrisImageUrl ? (
              <div className="flex flex-col items-center gap-3 rounded-2xl border bg-white p-4 text-center text-black">
                <p className="text-sm font-medium">{order.qrisPayload ? "Scan QRIS Sudaya, nominal sudah terisi" : "Scan QRIS Sudaya lalu bayar tepat"}</p>
                <p className="text-2xl font-bold tabular-nums" data-testid="qris-amount">
                  {formatRupiah(order.qrisAmount ?? order.total)}
                </p>
                {order.qrisAmount && order.qrisAmount !== order.total ? (
                  <p className="-mt-2 text-xs text-neutral-600">Termasuk kode unik {formatRupiah(order.qrisAmount - order.total)} agar pembayaranmu dikenali otomatis.</p>
                ) : null}
                {(() => {
                  const src = order.qrisPayload ? qrDataUrl(order.qrisPayload) : order.qrisImageUrl!;
                  return (
                    <>
                      <img src={src} alt="QRIS pembayaran Sudaya" className="w-full max-w-64 rounded-lg" data-testid={order.qrisPayload ? "qris-dynamic" : "qris-static"} />
                      <a
                        href={src}
                        download={`qris-sudaya-${order.reference}${order.qrisPayload ? ".gif" : ""}`}
                        target="_blank"
                        rel="noopener"
                        className={cn(buttonVariants({ variant: "outline" }), "min-h-11")}
                      >
                        Simpan gambar QRIS
                      </a>
                    </>
                  );
                })()}
                {order.proofWhatsapp && !order.qrisAuto ? (
                  <a
                    href={whatsappProofLink(order.proofWhatsapp, { reference: order.reference, customerName: order.customerName, total: formatRupiah(order.total), outletName: order.outletName })}
                    target="_blank"
                    rel="noopener noreferrer"
                    className={cn(buttonVariants(), "min-h-11 rounded-full")}
                    data-testid="qris-proof-whatsapp"
                  >
                    Sudah bayar? Kirim bukti via WhatsApp
                  </a>
                ) : null}
                <p className="text-xs text-neutral-600">
                  Pesan dari HP yang sama? Simpan gambar lalu pilih "scan dari galeri" di aplikasi bank/e-wallet. {order.qrisAuto ? "Setelah bayar, pembayaran terdeteksi otomatis dan halaman ini berubah sendiri." : "Setelah bayar, kasir mengonfirmasi dan halaman ini berubah sendiri."}
                  Kode pesanan <span className="font-mono font-semibold">{order.reference}</span>.
                </p>
              </div>
            ) : (
              <p className="text-sm">
                Tunjukkan kode <span className="font-mono font-semibold">{order.reference}</span> ke kasir dan bayar <span className="font-semibold">{formatRupiah(order.total)}</span>.
                Nomor antrean muncul setelah pembayaran dikonfirmasi.
              </p>
            )}
            {order.expiresAt ? <PaymentDeadline expiresAt={order.expiresAt} label={deadline.format(new Date(order.expiresAt))} /> : null}
          </div>
        ) : expired ? (
          <p className="text-sm">Batas waktu pembayaran habis, pesanan dibatalkan otomatis. Silakan pesan lagi bila masih ingin memesan.</p>
        ) : cancelled ? (
          <p className="text-sm">Pesanan ini dibatalkan. Hubungi kasir untuk informasi lebih lanjut.</p>
        ) : (
          <ol className="grid grid-cols-4 gap-2" aria-label="Progres pesanan">
            {STEPS.map((step, index) => {
              const done = index <= stepIndex;
              return (
                <li key={step.label} className="flex flex-col items-center gap-1.5 text-center">
                  <span
                    className={cn("flex size-8 items-center justify-center rounded-full border text-xs font-semibold", done ? "border-brand bg-brand text-brand-foreground" : "border-white/30 text-neutral-400")}
                    aria-current={index === stepIndex ? "step" : undefined}
                  >
                    {done ? <CheckIcon className="size-4" /> : index + 1}
                  </span>
                  <span className={cn("text-xs", done ? "text-white" : "text-neutral-400")}>{deskDelivery && step.label === "Siap" ? "Diantar" : step.label}</span>
                </li>
              );
            })}
          </ol>
        )}
        {payLater ? (
          <p className="rounded-2xl bg-white/10 px-4 py-3 text-sm" data-testid="pay-on-delivery">
            {meetingBill ? (
              <>
                Tagihan rapat <span className="font-semibold">{formatRupiah(order.total)}</span>
                {requestPending ? " (belum termasuk permintaan di luar menu)" : ""}. Dibayar setelah rapat selesai, tunai atau QRIS di kasir. Invoice sudah bisa
                dilihat di bawah.
              </>
            ) : requestPending ? (
              <>
                Bayar tunai saat pesanan diantar. Total final menunggu kasir mengisi harga permintaanmu (sementara{" "}
                <span className="font-semibold">{formatRupiah(order.total)}</span>).
              </>
            ) : (
              <>
                Siapkan uang tunai <span className="font-semibold">{formatRupiah(order.total)}</span>, dibayar saat pesanan diantar ke meja Anda.
              </>
            )}
          </p>
        ) : null}
        {order.status === "ready" ? (
          <p className="rounded-2xl bg-brand px-4 py-3 text-center text-base font-semibold text-brand-foreground">
            {deskDelivery ? "Pesanan sedang diantar ke meja Anda." : "Pesanan siap — silakan ambil di counter."}
          </p>
        ) : null}
      </section>

      <section className="flex flex-col gap-3 rounded-3xl border p-5 text-sm">
        <dl className="grid grid-cols-[8rem_1fr] gap-y-1.5">
          <dt className="text-muted-foreground">Kode pesanan</dt>
          <dd className="font-mono">{order.reference}</dd>
          <dt className="text-muted-foreground">Nama</dt>
          <dd>{order.customerName ?? "—"}</dd>
          <dt className="text-muted-foreground">Tipe</dt>
          <dd>
            {order.channel === "qr_table" && order.type === "dine_in" ? "Antar ke meja" : ORDER_TYPE_LABELS[order.type]}
            {order.tableNumber ? ` · Meja ${order.tableNumber}` : ""}
          </dd>
          <dt className="text-muted-foreground">Outlet</dt>
          <dd>{order.outletName}</dd>
          <dt className="text-muted-foreground">Dipesan</dt>
          <dd>{timeFormat.format(new Date(order.createdAt))}</dd>
          <dt className="text-muted-foreground">Pembayaran</dt>
          <dd>
            {meetingBill
              ? "Tagihan rapat · bayar setelah rapat"
              : `${order.paymentMethod === "cash" ? "Tunai" : (order.paymentMethod ?? "—")} · ${payLater ? "Bayar saat diantar" : PAYMENT_STATUS_LABELS[order.paymentStatus]}`}
          </dd>
        </dl>

        <ul className="flex flex-col divide-y border-t">
          {order.lines.map((line) => (
            <li key={line.id} className="flex gap-3 py-2.5">
              <span className="font-medium tabular-nums">{line.quantity}×</span>
              <div className="flex-1">
                <p className="font-medium">{line.productName}</p>
                {line.modifiers.length ? (
                  <p className="text-xs text-muted-foreground">{line.modifiers.map((m) => `${m.name}${m.priceDelta ? ` (${formatPriceDelta(m.priceDelta)})` : ""}`).join(", ")}</p>
                ) : null}
                {line.notes ? <p className="text-xs text-muted-foreground italic">“{line.notes}”</p> : null}
              </div>
              <span className="tabular-nums">{formatRupiah(line.lineTotal)}</span>
            </li>
          ))}
          {order.customRequest ? <CustomRequestRow request={order.customRequest} /> : null}
        </ul>
        <div className="flex justify-between border-t pt-3 text-base font-semibold">
          <span>Total</span>
          <span className="tabular-nums" data-testid="order-total">
            {formatRupiah(order.total)}
          </span>
        </div>
        {requestPending ? <p className="text-xs text-muted-foreground">Belum termasuk permintaan di luar menu; harganya diisi kasir.</p> : null}
      </section>

      {order.status === "completed" ? <FeedbackCard orderId={order.id} feedback={order.feedback ?? null} /> : null}

      {order.paymentStatus === "paid" || (order.meeting && !cancelled) ? (
        <Link href={`/order/status/${order.id}/invoice`} className={cn(buttonVariants({ size: "lg" }), "h-12 rounded-full")} data-testid="invoice-link">
          <FileTextIcon /> Lihat & unduh invoice
        </Link>
      ) : null}
      <Link href={`/order?outlet=${order.outletCode}`} className={cn(buttonVariants({ variant: "outline", size: "lg" }), "h-12 rounded-full")}>
        Pesan lagi
      </Link>
    </>
  );
}

/** Hitung mundur batas bayar. Penentu sebenarnya waktu database (pg_cron); ini hanya tampilan. */
function PaymentDeadline({ expiresAt, label }: { expiresAt: string; label: string }) {
  const [now, setNow] = useState<number | null>(null);
  useEffect(() => {
    setNow(Date.now());
    const timer = setInterval(() => setNow(Date.now()), 1000);
    return () => clearInterval(timer);
  }, []);
  const remaining = now === null ? null : Math.max(0, Math.floor((Date.parse(expiresAt) - now) / 1000));

  return (
    <p className="text-sm" aria-live="polite">
      {remaining === 0 ? (
        <span className="font-semibold text-destructive">Batas waktu pembayaran habis.</span>
      ) : (
        <>
          Bayar sebelum <span className="font-semibold">{label}</span>
          {remaining !== null ? (
            <span className="text-muted-foreground">
              {" "}
              (sisa {Math.floor(remaining / 60)}:{String(remaining % 60).padStart(2, "0")})
            </span>
          ) : null}
        </>
      )}
    </p>
  );
}

/** Saat status berubah menjadi "siap": bunyi singkat, getar, dan notifikasi browser (bila diizinkan). */
function useReadyAlert(status: string, deskDelivery: boolean, locationNote: string | null, cashDue: string | null) {
  const previous = useRef(status);
  useEffect(() => {
    const was = previous.current;
    previous.current = status;
    if (status !== "ready" || was === "ready") return;
    // Browser memblokir bunyi & getar sebelum pelanggan menyentuh halaman (mis. tombol notifikasi);
    // banner & notifikasi browser tetap tampil.
    const activated = !("userActivation" in navigator) || navigator.userActivation.hasBeenActive;
    try {
      const AudioCtx = window.AudioContext ?? (window as unknown as { webkitAudioContext?: typeof AudioContext }).webkitAudioContext;
      if (activated && AudioCtx) {
        const ctx = new AudioCtx();
        [0, 0.25].forEach((delay) => {
          const osc = ctx.createOscillator();
          const gain = ctx.createGain();
          osc.frequency.value = 880;
          gain.gain.value = 0.15;
          osc.connect(gain).connect(ctx.destination);
          osc.start(ctx.currentTime + delay);
          osc.stop(ctx.currentTime + delay + 0.18);
        });
      }
    } catch {
      // Audio tidak tersedia; banner & notifikasi tetap tampil.
    }
    if (activated) navigator.vibrate?.([200, 100, 200]);
    if ("Notification" in window && Notification.permission === "granted") {
      const body = deskDelivery
        ? `Pesananmu sedang diantar${locationNote ? ` ke ${locationNote}` : ""}.${cashDue ? ` Siapkan uang tunai ${cashDue}.` : ""}`
        : "Silakan ambil di counter.";
      // Chrome Android menolak `new Notification()`; helper ini tidak pernah menjatuhkan halaman.
      showSystemNotification(deskDelivery ? "Kopi Sudaya sedang diantar" : "Pesanan Sudaya siap", { body, tag: "sudaya-pesanan-siap" });
    }
  }, [status, deskDelivery, locationNote, cashDue]);
}

/** Izin notifikasi browser agar pelanggan dikabari walau pindah tab. */
function NotifyToggle() {
  const supported = typeof window !== "undefined" && "Notification" in window;
  const [permission, setPermission] = useState<string>(supported ? Notification.permission : "unsupported");
  if (!supported || permission !== "default") {
    return permission === "granted" ? <p className="text-center text-xs text-muted-foreground">Notifikasi aktif: Anda dikabari saat pesanan siap.</p> : null;
  }
  return (
    <button
      type="button"
      onClick={() => Notification.requestPermission().then(setPermission)}
      className="min-h-11 rounded-full border px-4 text-sm font-medium hover:border-foreground"
    >
      Aktifkan notifikasi saat pesanan siap
    </button>
  );
}

/** Ulasan setelah pesanan selesai: bintang 1–5 + komentar opsional, sekali per pesanan. */
function FeedbackCard({ orderId, feedback }: { orderId: string; feedback: { rating: number; comment: string | null } | null }) {
  const form = useForm({ rating: 0, comment: "" });
  if (feedback) {
    return (
      <section className="flex flex-col gap-2 rounded-3xl border p-5 text-sm" data-testid="feedback-done">
        <p className="font-semibold">Terima kasih atas ulasannya!</p>
        <Stars value={feedback.rating} />
        {feedback.comment ? <p className="text-muted-foreground italic">“{feedback.comment}”</p> : null}
      </section>
    );
  }
  return (
    <form
      className="flex flex-col gap-3 rounded-3xl border p-5 text-sm"
      data-testid="feedback-form"
      onSubmit={(e) => {
        e.preventDefault();
        form.post(`/order/status/${orderId}/feedback`, { preserveScroll: true });
      }}
    >
      <p className="font-semibold">Bagaimana pesananmu?</p>
      <div role="radiogroup" aria-label="Nilai pesanan" className="flex gap-1">
        {[1, 2, 3, 4, 5].map((n) => (
          <button
            key={n}
            type="button"
            role="radio"
            aria-checked={form.data.rating === n}
            aria-label={`${n} bintang`}
            onClick={() => form.setData("rating", n)}
            className="flex size-11 items-center justify-center rounded-full focus-visible:ring-3 focus-visible:ring-ring/50 focus-visible:outline-none"
          >
            <StarIcon className={cn("size-8", n <= form.data.rating ? "fill-brand text-brand" : "text-muted-foreground")} />
          </button>
        ))}
      </div>
      <Textarea
        aria-label="Komentar (opsional)"
        placeholder="Ceritakan pengalamanmu (opsional)"
        maxLength={500}
        value={form.data.comment}
        onChange={(e) => form.setData("comment", e.target.value)}
      />
      <Button type="submit" className="min-h-11 rounded-full" disabled={form.data.rating === 0 || form.processing}>
        Kirim ulasan
      </Button>
    </form>
  );
}

function Stars({ value }: { value: number }) {
  return (
    <p className="flex gap-0.5" aria-label={`${value} dari 5 bintang`}>
      {[1, 2, 3, 4, 5].map((n) => (
        <StarIcon key={n} aria-hidden className={cn("size-5", n <= value ? "fill-brand text-brand" : "text-muted-foreground")} />
      ))}
    </p>
  );
}

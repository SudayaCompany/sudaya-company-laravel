import { Head, Link } from "@inertiajs/react";
import { ArrowLeftIcon, PrinterIcon } from "lucide-react";

import { Brand } from "@/components/brand";
import { QrCode } from "@/components/qr-code";
import { Button } from "@/components/ui/button";

/** Stiker QR ulasan outlet untuk dicetak: pindai → beri bintang & komentar, tanpa pesanan. */
export default function FeedbackQr({ outlet }: { outlet: { id: string; code: string; name: string } }) {
  // QR berisi alamat web yang sedang dibuka: cetak dari domain HTTPS resmi, bukan dari laptop/localhost.
  const origin = window.location.origin;
  const url = `${origin}/feedback?outlet=${encodeURIComponent(outlet.code)}`;
  return (
    <div className="mx-auto flex w-full max-w-md flex-1 flex-col gap-6 p-4 sm:p-6 print:max-w-none print:p-0">
      <Head title={`QR ulasan ${outlet.name}`} />
      <style>{"@page { size: A5; margin: 10mm; } @media print { html, body { background: #fff; } }"}</style>
      <header className="flex flex-wrap items-center justify-between gap-3 print:hidden">
        <Link
          href={`/admin/feedback?outlet=${outlet.id}`}
          className="inline-flex min-h-10 items-center gap-1.5 text-sm text-muted-foreground hover:text-foreground pointer-coarse:min-h-11"
        >
          <ArrowLeftIcon className="size-4" aria-hidden /> Ulasan pelanggan
        </Link>
        <Button onClick={() => window.print()}>
          <PrinterIcon aria-hidden /> Cetak
        </Button>
      </header>
      <div className="print:hidden">
        <h1 className="text-2xl font-semibold tracking-tight">QR ulasan</h1>
        <p className="text-sm text-muted-foreground">Tempel di counter, meja, atau pintu keluar. Tes dengan kamera HP sebelum mencetak.</p>
        {!origin.startsWith("https://") ? (
          <p role="alert" className="mt-3 rounded-lg border border-warning/50 bg-warning/10 p-3 text-sm">
            QR ini berisi alamat <span className="font-mono">{origin}</span>, bukan domain resmi. Cetak dari alamat <strong>https://</strong> Sudaya setelah web
            online agar QR bisa dipindai pelanggan.
          </p>
        ) : null}
      </div>
      <div
        data-url={url}
        className="flex break-inside-avoid flex-col print:h-[185mm] print:justify-center print:gap-4 print:overflow-hidden print:break-after-page items-center gap-3 overflow-hidden rounded-3xl border-2 border-black bg-white pb-5 text-center text-black"
      >
        <div className="flex w-full flex-col items-center gap-1 bg-black px-4 py-3 text-white [-webkit-print-color-adjust:exact] [print-color-adjust:exact]">
          <Brand tone="light" className="text-xl" />
          <p className="text-[11px] tracking-[0.2em] uppercase">{outlet.name}</p>
        </div>
        <p className="text-2xl font-black print:text-4xl">Beri kami ulasan</p>
        <p className="-mt-2 text-lg tracking-widest">★★★★★</p>
        <QrCode value={url} label={`QR ulasan ${outlet.name}`} className="size-44 print:size-[9.5cm]" />
        <p className="px-4 text-xs">Pindai QR · pilih bintang · tulis masukanmu. Tanpa login, hanya 1 menit.</p>
      </div>
    </div>
  );
}

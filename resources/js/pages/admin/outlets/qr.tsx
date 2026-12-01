import { Head, Link } from "@inertiajs/react";
import { ArrowLeftIcon, PrinterIcon, TableIcon } from "lucide-react";
import { useState } from "react";

import { Brand } from "@/components/brand";
import { EmptyState } from "@/components/empty-state";
import { QrCode } from "@/components/qr-code";
import { Button } from "@/components/ui/button";
import { Checkbox } from "@/components/ui/checkbox";

type Props = {
  outlet: { id: string; code: string; name: string };
  tables: { id: string; number: string }[];
};

/** Alamat QR meja: halaman pesan customer untuk outlet + meja ini (domain web yang sedang dipakai). */
function tableUrl(code: string, number: string | null) {
  // number null = QR umum (channel qr_counter): tanpa divisi, cukup nama + metode bayar.
  return number === null
    ? `${window.location.origin}/order?outlet=${encodeURIComponent(code)}&src=qr`
    : `${window.location.origin}/order?outlet=${encodeURIComponent(code)}&table=${encodeURIComponent(number)}`;
}

const UMUM = { id: "umum", number: null };

/** Lembar QR meja untuk dicetak (A5, satu meja per lembar). Hanya meja aktif yang diterima checkout QR. */
export default function OutletQr({ outlet, tables }: Props) {
  // QR berisi alamat web yang sedang dibuka: cetak dari domain HTTPS resmi, bukan dari laptop/localhost.
  const origin = window.location.origin;
  const notPublic = !origin.startsWith("https://");
  // Pilih QR yang dicetak; yang tidak dipilih disembunyikan saat print.
  const sheets: { id: string; number: string | null }[] = [UMUM, ...tables];
  const [picked, setPicked] = useState<Set<string>>(() => new Set(sheets.map((t) => t.id)));
  const allPicked = picked.size === sheets.length;
  const toggle = (id: string, on: boolean) =>
    setPicked((prev) => {
      const next = new Set(prev);
      if (on) next.add(id);
      else next.delete(id);
      return next;
    });
  return (
    <div className="mx-auto flex w-full max-w-4xl flex-1 flex-col gap-6 p-4 sm:p-6 print:max-w-none print:p-0">
      <Head title={`QR meja ${outlet.name}`} />
      <style>{"@page { size: A5; margin: 10mm; } @media print { html, body { background: #fff; } }"}</style>
      <header className="flex flex-wrap items-center justify-between gap-3 print:hidden">
        <Link
          href={`/admin/outlets/${outlet.id}`}
          className="inline-flex min-h-10 items-center gap-1.5 text-sm text-muted-foreground hover:text-foreground pointer-coarse:min-h-11"
        >
          <ArrowLeftIcon className="size-4" aria-hidden /> {outlet.name}
        </Link>
        {sheets.length > 0 ? (
          <div className="flex flex-wrap items-center gap-3">
            <label className="flex min-h-10 items-center gap-2 text-sm">
              <Checkbox
                checked={allPicked}
                onCheckedChange={() => setPicked(allPicked ? new Set() : new Set(sheets.map((t) => t.id)))}
              />
              Pilih semua
            </label>
            <Button onClick={() => window.print()} disabled={picked.size === 0}>
              <PrinterIcon aria-hidden /> Cetak {picked.size} QR
            </Button>
          </div>
        ) : null}
      </header>
      <div className="print:hidden">
        <h1 className="text-2xl font-semibold tracking-tight">QR meja</h1>
        <p className="text-sm text-muted-foreground">
          QR divisi (nama meja = nama divisi): pelanggan mengisi nama dan nomor telepon. QR umum: cukup nama dan metode bayar. Semua pesanan diambil di counter.
          Tes satu QR dengan kamera HP sebelum mencetak semua.
        </p>
        {notPublic ? (
          <p role="alert" className="mt-3 rounded-lg border border-warning/50 bg-warning/10 p-3 text-sm" data-testid="qr-origin-warning">
            QR ini berisi alamat <span className="font-mono">{origin}</span>, bukan domain resmi. Cetak dari alamat <strong>https://</strong> Sudaya setelah web
            online agar QR bisa dipindai pelanggan.
          </p>
        ) : null}
      </div>

      {tables.length === 0 ? (
        <EmptyState icon={TableIcon} title="Belum ada QR divisi" description="Tambahkan meja (nama divisi) di pengaturan outlet. QR umum di bawah tetap bisa dicetak." />
      ) : null}
      <ul className="grid gap-4 sm:grid-cols-2 print:block">
          {sheets.map((table) => (
            <li
              key={table.id}
              data-url={tableUrl(outlet.code, table.number)}
              className={`relative flex break-inside-avoid flex-col print:h-[185mm] print:justify-center print:gap-4 print:overflow-hidden print:break-after-page items-center gap-3 overflow-hidden rounded-3xl border-2 border-black bg-white pb-5 text-center text-black ${picked.has(table.id) ? "" : "opacity-40 print:hidden"}`}
            >
              <Checkbox
                checked={picked.has(table.id)}
                onCheckedChange={(checked) => toggle(table.id, checked === true)}
                aria-label={`Cetak QR ${table.number ?? "umum"}`}
                className="absolute top-3 left-3 border-white bg-white print:hidden"
              />
              {/* Stiker QR (keputusan owner 1 Desember 2026): pindai → pesan → ambil di counter. */}
              <div className="flex w-full flex-col items-center gap-1 bg-black px-4 py-3 text-white [-webkit-print-color-adjust:exact] [print-color-adjust:exact]">
                <Brand tone="light" className="text-xl" />
                <p className="text-[11px] tracking-[0.2em] uppercase">{outlet.name}</p>
              </div>
              {/* QR umum: tanpa judul, QR diperbesar mengisi ruang judul. */}
              {table.number === null ? null : (
                <>
                  <p className="text-sm font-semibold tracking-wide uppercase">Pesan divisi</p>
                  <p className="-mt-2 text-5xl font-black print:text-7xl">{table.number}</p>
                </>
              )}
              <QrCode
                value={tableUrl(outlet.code, table.number)}
                label={`QR pesan ${table.number ?? "umum"}`}
                className={table.number === null ? "size-44 print:size-[9.5cm]" : "size-44 print:size-[7.5cm]"}
              />
              <ol className="grid w-full grid-cols-3 gap-2 px-4 text-[11px] leading-tight font-medium">
                <li className="flex flex-col items-center gap-1">
                  <span className="flex size-6 items-center justify-center rounded-full border-2 border-black font-bold">1</span>Pindai QR
                </li>
                <li className="flex flex-col items-center gap-1">
                  <span className="flex size-6 items-center justify-center rounded-full border-2 border-black font-bold">2</span>Pilih menu & isi data
                </li>
                <li className="flex flex-col items-center gap-1">
                  <span className="flex size-6 items-center justify-center rounded-full border-2 border-black font-bold">3</span>Ambil di counter
                </li>
              </ol>
              <p className="px-4 text-xs">Bayar tunai di kasir atau QRIS</p>
            </li>
          ))}
        </ul>
    </div>
  );
}

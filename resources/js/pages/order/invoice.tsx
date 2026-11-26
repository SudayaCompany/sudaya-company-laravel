import { Head, Link } from "@inertiajs/react";
import { ArrowLeftIcon, DownloadIcon, FileXIcon } from "lucide-react";

import { Brand } from "@/components/brand";
import { EmptyState } from "@/components/empty-state";
import { Button, buttonVariants } from "@/components/ui/button";
import { formatRupiah } from "@/lib/format";
import { ORDER_TYPE_LABELS, type CustomRequest, type OrderLine, type OrderType } from "@/lib/orders";
import { cn } from "@/lib/utils";

type InvoiceOrder = {
  id: string;
  reference: string;
  orderNumber: string | null;
  type: OrderType;
  tableNumber: string | null;
  customerName: string | null;
  locationNote?: string | null;
  total: number;
  createdAt: string;
  paidAt: string | null;
  paymentStatus: string;
  /** Meja rapat: invoice terbit sejak pesanan dibuat, dibayar setelah rapat. */
  meeting?: boolean;
  outletName: string;
  timezone: string;
  paymentMethod: string | null;
  lines: OrderLine[];
  customRequest?: CustomRequest | null;
};

/**
 * Invoice digital pelanggan: lunas, atau tagihan meja rapat yang belum dibayar. "Unduh PDF" memakai dialog cetak browser → Simpan sebagai PDF,
 * jadi tidak butuh pembuat PDF di server. Akses sama dengan halaman status: cookie perangkat pemesan.
 */
export default function InvoicePage({ order }: { order: InvoiceOrder | null }) {
  if (!order) {
    return (
      <div className="mx-auto flex w-full max-w-lg flex-1 flex-col gap-6 px-4 py-6">
        <Head title="Invoice">
          <meta name="robots" content="noindex, nofollow" />
        </Head>
        <Link href="/" className="w-fit rounded-md text-lg">
          <Brand />
        </Link>
        <EmptyState
          icon={FileXIcon}
          title="Invoice belum tersedia"
          description="Invoice muncul setelah pesanan lunas (pesanan meja rapat: langsung saat dipesan), dan hanya bisa dibuka dari HP/browser yang dipakai saat memesan."
        />
      </div>
    );
  }

  const time = new Intl.DateTimeFormat("id-ID", { dateStyle: "long", timeStyle: "short", timeZone: order.timezone });
  const invoiceNo = `INV-${order.reference}`;
  const priced = order.customRequest?.status === "priced" ? order.customRequest : null;
  const paid = order.paymentStatus === "paid";

  return (
    <div className="mx-auto flex w-full max-w-2xl flex-1 flex-col gap-4 px-4 py-6 print:max-w-none print:p-0">
      <Head title={invoiceNo}>
        <meta name="robots" content="noindex, nofollow" />
      </Head>
      <style>{"@page { size: A4; margin: 14mm; } @media print { html, body { background: #fff; } }"}</style>

      <div className="flex flex-wrap items-center justify-between gap-2 print:hidden">
        <Link href={`/order/status/${order.id}`} className={cn(buttonVariants({ variant: "ghost" }), "min-h-11")}>
          <ArrowLeftIcon /> Status pesanan
        </Link>
        <Button size="lg" onClick={() => window.print()} data-testid="invoice-download">
          <DownloadIcon /> Unduh PDF
        </Button>
      </div>
      <p className="text-xs text-muted-foreground print:hidden">Di jendela cetak, pilih tujuan "Simpan sebagai PDF".</p>

      <article className="flex flex-col gap-6 rounded-2xl border bg-white p-6 text-black shadow-sm print:rounded-none print:border-0 print:p-0 print:shadow-none">
        <header className="flex flex-wrap items-start justify-between gap-4">
          <div className="flex flex-col gap-1">
            <Brand />
            <p className="text-sm text-neutral-600">{order.outletName}</p>
          </div>
          <div className="text-right">
            <p className="text-2xl font-bold tracking-tight">INVOICE</p>
            <p className="font-mono text-sm">{invoiceNo}</p>
            {paid ? (
              <span className="mt-1 inline-block rounded-full bg-green-100 px-3 py-0.5 text-xs font-semibold text-green-800">LUNAS</span>
            ) : (
              <span className="mt-1 inline-block rounded-full bg-amber-100 px-3 py-0.5 text-xs font-semibold text-amber-900" data-testid="invoice-unpaid">
                BELUM LUNAS
              </span>
            )}
          </div>
        </header>

        <dl className="grid grid-cols-2 gap-x-6 gap-y-2 text-sm sm:grid-cols-3">
          {[
            ["Nomor antrean", order.orderNumber ?? "-"],
            ["Tanggal pesan", time.format(new Date(order.createdAt))],
            ["Dibayar", order.paidAt ? time.format(new Date(order.paidAt)) : order.meeting ? "Setelah rapat" : "-"],
            ["Metode bayar", !paid ? "-" : order.paymentMethod === "cash" ? "Tunai" : (order.paymentMethod ?? "-").toUpperCase()],
            ["Jenis", ORDER_TYPE_LABELS[order.type]],
            ...(order.tableNumber ? [[order.meeting ? "Ruang rapat" : "Meja", order.tableNumber]] : []),
            ...(order.customerName ? [["Pelanggan", order.customerName]] : []),
            ...(order.locationNote ? [["Lokasi", order.locationNote]] : []),
          ].map(([label, value]) => (
            <div key={label} className="min-w-0">
              <dt className="text-xs text-neutral-500">{label}</dt>
              <dd className="font-medium break-words">{value}</dd>
            </div>
          ))}
        </dl>

        <table className="w-full text-sm">
          <thead>
            <tr className="border-b border-neutral-300 text-left text-xs text-neutral-500">
              <th className="py-2 font-medium">Item</th>
              <th className="py-2 text-center font-medium">Qty</th>
              <th className="py-2 text-right font-medium">Harga</th>
              <th className="py-2 text-right font-medium">Jumlah</th>
            </tr>
          </thead>
          <tbody>
            {order.lines.map((line) => (
              <tr key={line.id} className="border-b border-neutral-200 align-top">
                <td className="py-2 pr-2">
                  <p className="font-medium">{line.productName}</p>
                  {line.modifiers.map((m) => (
                    <p key={`${m.groupName}:${m.name}`} className="text-xs text-neutral-600">
                      {m.name}
                      {m.priceDelta ? ` (+${formatRupiah(m.priceDelta)})` : ""}
                    </p>
                  ))}
                  {line.notes ? <p className="text-xs text-neutral-600 italic">Catatan: {line.notes}</p> : null}
                </td>
                <td className="py-2 text-center tabular-nums">{line.quantity}</td>
                <td className="py-2 text-right tabular-nums">{formatRupiah(line.unitPrice + line.modifiersTotal)}</td>
                <td className="py-2 text-right tabular-nums">{formatRupiah(line.lineTotal)}</td>
              </tr>
            ))}
            {priced ? (
              <tr className="border-b border-neutral-200 align-top">
                <td className="py-2 pr-2">
                  <p className="font-medium">Permintaan khusus</p>
                  <p className="text-xs text-neutral-600">{priced.text}</p>
                </td>
                <td className="py-2 text-center tabular-nums">1</td>
                <td className="py-2 text-right tabular-nums">{formatRupiah(priced.price ?? 0)}</td>
                <td className="py-2 text-right tabular-nums">{formatRupiah(priced.price ?? 0)}</td>
              </tr>
            ) : null}
          </tbody>
          <tfoot>
            <tr>
              <td colSpan={3} className="pt-3 text-right font-semibold">
                Total
              </td>
              <td className="pt-3 text-right text-lg font-bold tabular-nums" data-testid="invoice-total">
                {formatRupiah(order.total)}
              </td>
            </tr>
          </tfoot>
        </table>

        <footer className="border-t border-neutral-200 pt-4 text-center text-xs text-neutral-500">
          Kode pesanan <span className="font-mono">{order.reference}</span> · Terima kasih telah mendukung petani kopi bersama Sudaya Coffee.
        </footer>
      </article>
    </div>
  );
}

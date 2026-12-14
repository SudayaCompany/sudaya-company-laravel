import { Link, router } from "@inertiajs/react";
import { BanknoteIcon, Loader2Icon, QrCodeIcon } from "lucide-react";
import { useState } from "react";

import { ConfirmAction } from "@/components/confirm-action";
import { MoneyInput } from "@/components/money-input";
import { OrderStatusBadge } from "@/components/orders/order-parts";
import { Button } from "@/components/ui/button";
import { Label } from "@/components/ui/label";
import { formatRupiah } from "@/lib/format";
import { amountFromDigits } from "@/lib/money";
import { NO_NAME_LABEL, type OrderStatus } from "@/lib/orders";

export type MeetingBill = {
  tableNumber: string;
  total: number;
  requestPending: boolean;
  orders: { id: string; reference: string; orderNumber: string | null; customerName: string | null; customerDepartment: string | null; status: OrderStatus; total: number; createdAt: string }[];
};

/** null = hanya memantau (area admin / tanpa izin terima pembayaran). */
export type MeetingPay = { cashSessionOpen: boolean; qris: boolean } | null;

/** Open bill rapat: pesanan belum lunas per ruang rapat, dilunasi kasir dalam satu pembayaran. */
export function MeetingBills({ bills, pay, ordersBase, outletId }: { bills: MeetingBill[]; pay: MeetingPay; ordersBase: string; outletId: string }) {
  if (bills.length === 0) return null;
  return (
    <section aria-labelledby="meeting-bills-title" className="flex flex-col gap-2">
      <h2 id="meeting-bills-title" className="text-sm font-semibold">
        Open bill rapat
      </h2>
      {bills.map((bill) => (
        <details key={bill.tableNumber} className="rounded-xl border border-l-4 border-l-destructive bg-background" data-testid="meeting-bill">
          <summary className="flex min-h-11 cursor-pointer flex-wrap items-center justify-between gap-2 p-3">
            <span className="font-semibold">
              {bill.tableNumber} <span className="font-normal text-muted-foreground">· {bill.orders.length} pesanan</span>
            </span>
            <span className="font-bold tabular-nums">{formatRupiah(bill.total)}</span>
          </summary>
          <div className="flex flex-col gap-3 border-t p-3">
            <ul className="flex flex-col divide-y text-sm">
              {bill.orders.map((order) => (
                <li key={order.id}>
                  <Link href={`${ordersBase}/${order.id}`} className="flex min-h-11 items-center justify-between gap-3 py-1.5 hover:underline">
                    <span className="min-w-0 truncate">
                      <span className="font-mono text-xs text-muted-foreground">{order.orderNumber ?? order.reference}</span> {order.customerName ?? NO_NAME_LABEL}
                      {order.customerDepartment ? ` · ${order.customerDepartment}` : ""}
                    </span>
                    <span className="flex shrink-0 items-center gap-2">
                      <OrderStatusBadge status={order.status} />
                      <span className="tabular-nums">{formatRupiah(order.total)}</span>
                    </span>
                  </Link>
                </li>
              ))}
            </ul>
            {pay === null ? null : bill.requestPending ? (
              <p className="rounded-lg bg-warning/15 px-3 py-2 text-sm text-warning-strong">
                Ada permintaan di luar menu yang belum diberi harga. Buka pesanannya, isi harga, lalu tagihan bisa dilunasi.
              </p>
            ) : (
              // Total atau isi tagihan berubah (pesanan baru masuk) → form diulang dengan angka baru.
              <PayBill key={`${bill.total}:${bill.orders.length}`} bill={bill} pay={pay} outletId={outletId} />
            )}
          </div>
        </details>
      ))}
    </section>
  );
}

function PayBill({ bill, pay, outletId }: { bill: MeetingBill; pay: NonNullable<MeetingPay>; outletId: string }) {
  const [tendered, setTendered] = useState(String(bill.total));
  const [pending, setPending] = useState(false);
  const amount = amountFromDigits(tendered);
  const valid = amount !== null && amount >= bill.total;
  const submit = (data: { method: "cash"; tenderedAmount: number } | { method: "qris" }) =>
    router.post("/pos/meeting-bills/pay", { ...data, orderIds: bill.orders.map((o) => o.id) }, { preserveScroll: true, onStart: () => setPending(true), onFinish: () => setPending(false) });

  return (
    <div className="flex flex-col gap-3">
      {pay.cashSessionOpen ? (
        <form
          className="flex flex-col gap-2"
          onSubmit={(e) => {
            e.preventDefault();
            if (valid) submit({ method: "cash", tenderedAmount: amount });
          }}
        >
          <Label htmlFor={`tendered-${bill.tableNumber}`}>Uang tunai diterima</Label>
          <MoneyInput id={`tendered-${bill.tableNumber}`} value={tendered} onValueChange={setTendered} className="h-12 text-lg font-semibold" />
          <p className="text-sm text-muted-foreground tabular-nums" aria-live="polite">
            Kembalian {valid ? formatRupiah(amount - bill.total) : "—"}
          </p>
          <Button type="submit" variant="success" size="lg" disabled={!valid || pending}>
            {pending ? <Loader2Icon className="animate-spin" /> : <BanknoteIcon />} Lunasi tunai {formatRupiah(bill.total)}
          </Button>
        </form>
      ) : (
        <p className="rounded-lg bg-destructive/10 px-3 py-2 text-sm text-destructive-strong">
          Sesi kas belum dibuka.{" "}
          <Link href={`/pos/cash?outlet=${outletId}`} className="font-medium underline">
            Buka sesi kas
          </Link>{" "}
          untuk menerima uang tunai.
        </p>
      )}
      {pay.qris ? (
        <ConfirmAction
          trigger={
            <Button variant="outline" size="lg" disabled={pending}>
              <QrCodeIcon /> Lunasi dengan QRIS
            </Button>
          }
          title="Dana QRIS sudah masuk?"
          description={`Pastikan ${formatRupiah(bill.total)} untuk ${bill.orders.length} pesanan ${bill.tableNumber} sudah tercatat di aplikasi QRIS/bank Sudaya.`}
          confirmLabel="Ya, dana sudah masuk"
          destructive={false}
          onConfirm={() => submit({ method: "qris" })}
        />
      ) : null}
    </div>
  );
}

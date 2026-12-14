import { Head, Link, router } from "@inertiajs/react";
import { ChevronLeftIcon, ChevronRightIcon, ReceiptTextIcon } from "lucide-react";

import { EmptyState } from "@/components/empty-state";
import { LiveRefresh } from "@/components/orders/live-refresh";
import { MeetingBills, type MeetingBill, type MeetingPay } from "@/components/orders/meeting-bills";
import { OrderStatusBadge, PaymentStatusBadge } from "@/components/orders/order-parts";
import { Button, buttonVariants } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { NativeSelect, NativeSelectOption } from "@/components/ui/native-select";
import { AreaPage } from "@/layouts/area-layout";
import { areaBase, type Area } from "@/lib/area";
import { formatRupiah } from "@/lib/format";
import { CHANNEL_LABELS, NO_NAME_LABEL, ORDER_TYPE_LABELS, type OrderChannel, type OrderStatus, type OrderType, type PaymentStatus } from "@/lib/orders";
import { cn } from "@/lib/utils";

type Row = {
  id: string;
  reference: string;
  orderNumber: string | null;
  channel: OrderChannel;
  type: OrderType;
  status: OrderStatus;
  paymentStatus: PaymentStatus;
  customerName: string | null;
  tableNumber: string | null;
  total: number;
  createdAt: string;
};

type Props = {
  area?: Area;
  outlet: { id: string; name: string; timezone: string };
  outlets: { id: string; name: string }[];
  view: "pending" | "active" | "done" | "paid" | "today";
  topic: string;
  q: string | null;
  date: string;
  today: string;
  meetingBills: MeetingBill[];
  meetingPay: MeetingPay;
  list: { rows: Row[]; total: number; page: number; pageCount: number; counts: Record<Props["view"], number> };
};

const VIEWS = [
  { id: "pending", label: "Belum bayar" },
  { id: "active", label: "Diproses" },
  { id: "done", label: "Selesai" },
  { id: "paid", label: "Lunas" },
  { id: "today", label: "Semua" },
] as const;

function query(params: Record<string, string | number | null | undefined>) {
  const search = new URLSearchParams();
  for (const [key, value] of Object.entries(params)) if (value !== null && value !== undefined && value !== "") search.set(key, String(value));
  const text = search.toString();
  return text ? `?${text}` : "";
}

export default function PosOrdersPage({ area = "pos", outlet, outlets, view, q, date, today, list, topic, meetingBills, meetingPay }: Props) {
  const base = `${areaBase(area)}/orders`;
  const time = new Intl.DateTimeFormat("id-ID", { timeStyle: "short", timeZone: outlet.timezone });
  const isToday = date === today;
  // Hari ini tidak ditulis di URL, supaya tautan lama tetap berarti "hari ini".
  const dateParam = isToday ? null : date;
  const dateLabel = new Intl.DateTimeFormat("id-ID", { dateStyle: "full", timeZone: "UTC" }).format(new Date(`${date}T00:00:00Z`));
  const goToDate = (value: string) => router.visit(`${base}${query({ outlet: outlet.id, view, date: value && value !== today ? value : null })}`);

  return (
    <AreaPage area={area} outletId={outlet.id} className="max-w-4xl">
      <Head title="Pesanan" />
        <div className="flex flex-wrap items-center justify-between gap-3">
          <div>
            <h1 className={cn("font-semibold", area === "admin" ? "text-2xl tracking-tight" : "text-xl")}>{isToday ? "Pesanan hari ini" : "Pesanan"}</h1>
            <p className="text-sm text-muted-foreground">
              {outlet.name} · {dateLabel}
            </p>
          </div>
          <div className="flex items-center gap-2">
            <Input type="date" aria-label="Tanggal pesanan" value={date} max={today} onChange={(e) => goToDate(e.target.value)} className="w-auto bg-background" />
            {isToday ? null : (
              <Button variant="outline" onClick={() => goToDate(today)}>
                Hari ini
              </Button>
            )}
          </div>
          <LiveRefresh topic={topic} only={["list", "meetingBills", "meetingPay"]} />
          {outlets.length > 1 ? (
            <NativeSelect aria-label="Outlet" value={outlet.id} onChange={(e) => router.visit(`${base}${query({ outlet: e.target.value, view, date: dateParam })}`)}>
              {outlets.map((o) => (
                <NativeSelectOption key={o.id} value={o.id}>
                  {o.name}
                </NativeSelectOption>
              ))}
            </NativeSelect>
          ) : null}
        </div>

        <MeetingBills bills={meetingBills} pay={meetingPay} ordersBase={base} outletId={outlet.id} />

        <div className="flex flex-wrap items-center gap-2">
          {VIEWS.map((v) => (
            <Link
              key={v.id}
              href={`${base}${query({ outlet: outlet.id, view: v.id, date: dateParam })}`}
              aria-current={v.id === view ? "page" : undefined}
              className={cn(
                "flex min-h-10 items-center rounded-full border px-4 text-sm font-medium pointer-coarse:min-h-11",
                v.id === view ? "border-espresso bg-espresso text-espresso-foreground" : "bg-background hover:border-foreground",
              )}
            >
              {v.label}
              <span
                className={cn(
                  "ml-1.5 rounded-full px-1.5 text-xs tabular-nums",
                  v.id === "pending" && list.counts.pending > 0 ? "bg-destructive text-white" : v.id === view ? "bg-white/20" : "bg-muted",
                )}
              >
                {list.counts[v.id]}
              </span>
            </Link>
          ))}
          <form
            className="flex w-full gap-2 sm:ml-auto sm:w-auto"
            onSubmit={(e) => {
              e.preventDefault();
              const value = String(new FormData(e.currentTarget).get("q") ?? "").trim();
              router.visit(`${base}${query({ outlet: outlet.id, view, q: value, date: dateParam })}`);
            }}
          >
            <Input
              type="search"
              name="q"
              defaultValue={q ?? ""}
              maxLength={60}
              placeholder="Kode / nomor / nama"
              aria-label="Cari pesanan"
              className="w-full bg-background sm:w-56"
            />
            <Button type="submit" variant="outline">
              Cari
            </Button>
          </form>
        </div>

        {list.rows.length === 0 ? (
          <EmptyState
            icon={ReceiptTextIcon}
            title="Tidak ada pesanan"
            description={view === "pending" ? "Semua pesanan pada tanggal ini sudah dibayar." : "Belum ada pesanan pada filter ini."}
          />
        ) : (
          <ul className="flex flex-col gap-2">
            {list.rows.map((order) => {
              const unpaid = order.paymentStatus === "pending" && order.status !== "cancelled";
              return (
                <li key={order.id}>
                  <Link
                    href={`${base}/${order.id}`}
                    className={cn(
                      "flex flex-wrap items-center gap-x-4 gap-y-2 rounded-xl border border-l-4 bg-background p-3 transition-colors hover:border-foreground",
                      unpaid ? "border-l-destructive" : order.paymentStatus === "paid" ? "border-l-success" : "border-l-muted-foreground/40",
                    )}
                  >
                    {/* Kapan dipesan: jam besar supaya antrean mudah diurutkan dengan mata. */}
                    <span className="flex w-16 flex-col">
                      <span className="text-lg font-bold tabular-nums">{time.format(new Date(order.createdAt))}</span>
                      <span className="font-mono text-xs text-muted-foreground">{order.orderNumber ?? order.reference}</span>
                    </span>
                    <span className="min-w-0 flex-1">
                      <span className="block truncate font-semibold">{order.customerName ?? NO_NAME_LABEL}</span>
                      <span className="block text-xs text-muted-foreground">
                        {CHANNEL_LABELS[order.channel]} · {ORDER_TYPE_LABELS[order.type]}
                        {order.tableNumber ? ` · ${order.tableNumber}` : ""}
                      </span>
                    </span>
                    <span className="flex flex-col items-end gap-1">
                      <span className="font-semibold tabular-nums">{formatRupiah(order.total)}</span>
                      <span className="flex flex-wrap justify-end gap-1.5">
                        {order.status === "pending_payment" ? null : <OrderStatusBadge status={order.status} />}
                        <PaymentStatusBadge status={order.paymentStatus} />
                      </span>
                    </span>
                  </Link>
                </li>
              );
            })}
          </ul>
        )}

        {list.pageCount > 1 ? (
          <nav aria-label="Halaman" className="flex items-center justify-between text-sm">
            <span className="text-muted-foreground">
              {list.total} pesanan · halaman {list.page} dari {list.pageCount}
            </span>
            <span className="flex gap-2">
              {list.page > 1 ? (
                <Link href={`${base}${query({ outlet: outlet.id, view, q, date: dateParam, page: list.page - 1 })}`} className={buttonVariants({ variant: "outline", size: "sm" })}>
                  <ChevronLeftIcon /> Sebelumnya
                </Link>
              ) : null}
              {list.page < list.pageCount ? (
                <Link href={`${base}${query({ outlet: outlet.id, view, q, date: dateParam, page: list.page + 1 })}`} className={buttonVariants({ variant: "outline", size: "sm" })}>
                  Berikutnya <ChevronRightIcon />
                </Link>
              ) : null}
            </span>
          </nav>
        ) : null}
    </AreaPage>
  );
}

import { Head, Link, router } from "@inertiajs/react";
import {
  BanknoteIcon,
  CheckCircle2Icon,
  CoffeeIcon,
  Loader2Icon,
  MinusIcon,
  NotebookPenIcon,
  PlusIcon,
  PrinterIcon,
  QrCodeIcon,
  SearchIcon,
  ShoppingCartIcon,
  StoreIcon,
  Trash2Icon,
  TriangleAlertIcon,
  WalletIcon,
  XIcon,
} from "lucide-react";
import { useEffect, useMemo, useRef, useState, useSyncExternalStore } from "react";
import qrcode from "qrcode-generator";
import { toast } from "sonner";

import { ItemNotesField, ModifierGroupField, QuantityStepper, useProductSelection } from "@/components/catalog/product-options";
import { ConfirmAction } from "@/components/confirm-action";
import { MoneyInput } from "@/components/money-input";
import type { StorefrontProduct } from "@/components/storefront/storefront";
import { Badge } from "@/components/ui/badge";
import { Button, buttonVariants } from "@/components/ui/button";
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { NativeSelect, NativeSelectOption } from "@/components/ui/native-select";
import { Sheet, SheetContent, SheetHeader, SheetTitle } from "@/components/ui/sheet";
import { Textarea } from "@/components/ui/textarea";
import { PosLayout } from "@/layouts/pos-layout";
import { priceSelection } from "@/lib/catalog/pricing";
import { formatMenuPrice, formatPriceDelta, formatRupiah, hasMenuPrice } from "@/lib/format";
import { amountFromDigits, shortRupiah, tenderSuggestions } from "@/lib/money";
import { ORDER_CONFLICT_MESSAGE, ORDER_TYPE_LABELS, postJson, type OrderType } from "@/lib/orders";
import { cn } from "@/lib/utils";

const DESKTOP_QUERY = "(min-width: 1024px)";
function subscribeDesktop(callback: () => void) {
  const media = window.matchMedia(DESKTOP_QUERY);
  media.addEventListener("change", callback);
  return () => media.removeEventListener("change", callback);
}
/** Keranjang dirender sekali saja: panel samping (desktop) atau sheet (HP/tablet). */
function useIsDesktop() {
  return useSyncExternalStore(subscribeDesktop, () => window.matchMedia(DESKTOP_QUERY).matches, () => true);
}

type PosLine = { key: string; product: StorefrontProduct; modifierIds: string[]; quantity: number; notes: string | null };
type Placed = {
  orderId: string;
  reference: string;
  total: number;
  replayed: boolean;
  orderNumber: string | null;
  change: number | null;
  warning: string | null;
  /** amount: total + kode unik APIQris (lunas terdeteksi otomatis); null = QRIS statis. */
  qris: { payload: string | null; imageUrl: string | null; amount?: number | null } | null;
};
type PayMethod = "cash" | "qris";

type Props = {
  outlet: { id: string; name: string };
  outlets: { id: string; name: string }[];
  categories: { id: string; name: string }[];
  products: StorefrontProduct[];
  canConfirmCash: boolean;
  cashSessionOpen: boolean;
  storeOpen: boolean;
  qrisEnabled: boolean;
};

const lineKey = (productId: string, modifierIds: string[], notes: string | null) => `${productId}|${[...modifierIds].sort().join(",")}|${notes ?? ""}`;

/** Gabungkan baris dengan isi sama (produk, pilihan, catatan) agar keranjang tetap ringkas. */
function mergeLine(current: PosLine[], line: Omit<PosLine, "key">) {
  const key = lineKey(line.product.id, line.modifierIds, line.notes);
  const existing = current.find((l) => l.key === key);
  if (existing) return current.map((l) => (l.key === key ? { ...l, quantity: l.quantity + line.quantity } : l));
  return [...current, { ...line, key }];
}

/** Terminal kasir. Harga di layar perkiraan; harga sah dihitung order engine di server. */
export default function PosPage({ outlet, outlets, categories, products, canConfirmCash, cashSessionOpen, storeOpen, qrisEnabled }: Props) {
  const [query, setQuery] = useState("");
  const [category, setCategory] = useState<string | null>(null);
  const [picking, setPicking] = useState<StorefrontProduct | null>(null);
  const [lines, setLines] = useState<PosLine[]>([]);
  const [cartOpen, setCartOpen] = useState(false);
  const [result, setResult] = useState<Placed | null>(null);
  const [announcement, setAnnouncement] = useState("");
  const desktop = useIsDesktop();

  const visible = useMemo(() => {
    const q = query.trim().toLowerCase();
    return products.filter((p) => (!category || p.categoryId === category) && (!q || p.name.toLowerCase().includes(q)));
  }, [products, category, query]);
  const itemCount = lines.reduce((sum, l) => sum + l.quantity, 0);
  // Jumlah per produk untuk lencana di kartu: kasir langsung lihat apa yang sudah masuk keranjang.
  const inCart = useMemo(() => {
    const m = new Map<string, number>();
    for (const l of lines) m.set(l.product.id, (m.get(l.product.id) ?? 0) + l.quantity);
    return m;
  }, [lines]);
  const [flash, setFlash] = useState<{ key: string; at: number } | null>(null);

  function addLine(line: Omit<PosLine, "key">) {
    setLines((current) => mergeLine(current, line));
    setFlash({ key: lineKey(line.product.id, line.modifierIds, line.notes), at: Date.now() });
    setAnnouncement(`${line.quantity} ${line.product.name} ditambahkan`);
  }

  // Produk tanpa pilihan langsung masuk keranjang (1 ketukan); catatan bisa ditambah dari keranjang.
  function onProduct(product: StorefrontProduct) {
    if (product.groups.length === 0) addLine({ product, modifierIds: [], quantity: 1, notes: null });
    else setPicking(product);
  }

  const cart = (
    <PosCart
      outletId={outlet.id}
      lines={lines}
      itemCount={itemCount}
      setLines={setLines}
      flash={flash}
      canConfirmCash={canConfirmCash}
      cashSessionOpen={cashSessionOpen}
      qrisEnabled={qrisEnabled}
      onPlaced={(placed) => {
        setCartOpen(false);
        setResult(placed);
      }}
    />
  );

  return (
    <PosLayout outletId={outlet.id}>
      <Head title="Kasir" />
      <p className="sr-only" aria-live="polite">
        {announcement}
      </p>
      <div className="grid flex-1 lg:grid-cols-[1fr_26rem] xl:grid-cols-[1fr_28rem]">
        <section className="flex min-w-0 flex-col gap-3 p-4 pb-28 lg:pb-4">
          <div className="flex flex-wrap items-center gap-2">
            <div className="relative min-w-48 flex-1">
              <SearchIcon className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground" aria-hidden />
              <Input
                type="search"
                value={query}
                onChange={(e) => setQuery(e.target.value)}
                placeholder="Cari produk"
                aria-label="Cari produk"
                className="h-11 bg-background pl-9 text-base [&::-webkit-search-cancel-button]:hidden"
              />
              {query ? (
                <button
                  type="button"
                  onClick={() => setQuery("")}
                  aria-label="Hapus pencarian"
                  className="absolute top-1/2 right-1 flex size-9 -translate-y-1/2 items-center justify-center rounded-md text-muted-foreground hover:text-foreground"
                >
                  <XIcon className="size-4" aria-hidden />
                </button>
              ) : null}
            </div>
            {outlets.length > 1 ? (
              <NativeSelect aria-label="Outlet" value={outlet.id} onChange={(e) => router.visit(`/pos?outlet=${e.target.value}`)} className="h-11">
                {outlets.map((o) => (
                  <NativeSelectOption key={o.id} value={o.id}>
                    {o.name}
                  </NativeSelectOption>
                ))}
              </NativeSelect>
            ) : (
              <span className="text-sm text-muted-foreground">{outlet.name}</span>
            )}
            {canConfirmCash ? <CashStatus outletId={outlet.id} open={cashSessionOpen} /> : null}
            <StoreStatus outletId={outlet.id} open={storeOpen} />
          </div>

          <div className="-mx-4 flex gap-2 overflow-x-auto px-4 pb-1 [scrollbar-width:none]" role="group" aria-label="Kategori">
            {[{ id: null, name: "Semua" }, ...categories].map((c) => (
              <button
                key={c.id ?? "all"}
                type="button"
                onClick={() => setCategory(c.id)}
                aria-pressed={category === c.id}
                className={cn(
                  "flex min-h-10 shrink-0 items-center rounded-full border px-4 text-sm font-medium transition-colors pointer-coarse:min-h-11",
                  category === c.id ? "border-espresso bg-espresso text-espresso-foreground" : "bg-background hover:border-foreground",
                )}
              >
                {c.name}
              </button>
            ))}
          </div>

          {visible.length === 0 ? (
            <p className="py-16 text-center text-sm text-muted-foreground">{products.length === 0 ? "Belum ada menu aktif di outlet ini." : "Produk tidak ditemukan."}</p>
          ) : (
            <div className="grid grid-cols-2 gap-3 sm:grid-cols-3 xl:grid-cols-4">
              {visible.map((product) => (
                <button
                  key={product.id}
                  type="button"
                  disabled={!product.isAvailable || !hasMenuPrice(product.price)}
                  onClick={() => onProduct(product)}
                  aria-label={inCart.has(product.id) ? `${product.name}, ${inCart.get(product.id)} di keranjang` : undefined}
                  className={cn(
                    "group flex flex-col overflow-hidden rounded-xl border bg-background text-left transition-[box-shadow,transform] duration-150 hover:shadow-md focus-visible:ring-3 focus-visible:ring-ring/50 focus-visible:outline-none active:scale-[0.98] disabled:cursor-not-allowed disabled:opacity-50",
                    inCart.has(product.id) && "border-espresso ring-2 ring-espresso",
                  )}
                >
                  <div className="relative aspect-[5/3] bg-cream">
                    {product.imageUrl ? (
                      <img src={product.imageUrl} alt="" loading="lazy" className="size-full object-cover" />
                    ) : (
                      <CoffeeIcon className="absolute inset-0 m-auto size-7 text-muted-foreground/40" aria-hidden />
                    )}
                    {inCart.has(product.id) ? (
                      <span
                        key={flash?.key.startsWith(`${product.id}|`) ? flash.at : "same"}
                        className="absolute top-2 right-2 flex h-7 min-w-7 animate-in items-center justify-center rounded-full bg-espresso px-2 text-sm font-bold text-espresso-foreground tabular-nums shadow zoom-in-150"
                        aria-hidden
                      >
                        {inCart.get(product.id)}
                      </span>
                    ) : null}
                    {!product.isAvailable ? (
                      <Badge variant="destructive" className="absolute top-2 left-2">
                        Habis
                      </Badge>
                    ) : null}
                  </div>
                  <div className="flex flex-1 flex-col gap-1 p-3">
                    <span className="line-clamp-2 leading-snug font-medium">{product.name}</span>
                    <span className="mt-auto flex items-center justify-between gap-2">
                      <span className={cn("font-semibold tabular-nums", !hasMenuPrice(product.price) && "font-medium text-muted-foreground")}>
                        {formatMenuPrice(product.price)}
                      </span>
                      {product.isAvailable && hasMenuPrice(product.price) ? (
                        <span className="text-xs text-muted-foreground">{product.groups.length ? "Pilih varian" : "Tambah"}</span>
                      ) : null}
                    </span>
                  </div>
                </button>
              ))}
            </div>
          )}
        </section>

        {desktop ? <aside className="flex flex-col border-l bg-background">{cart}</aside> : null}

        <div className="fixed inset-x-0 bottom-0 z-30 border-t bg-background p-3 lg:hidden">
          <Button size="xl" className="w-full justify-between" onClick={() => setCartOpen(true)}>
            <span key={flash?.at} className="flex animate-in items-center gap-2 zoom-in-125">
              <ShoppingCartIcon /> {itemCount} item
            </span>
            <span className="tabular-nums">{formatRupiah(estimateTotal(lines))}</span>
          </Button>
        </div>
        <Sheet open={cartOpen && !desktop} onOpenChange={setCartOpen}>
          <SheetContent side="bottom" className="max-h-[92svh] gap-0 p-0">
            <SheetHeader className="sr-only">
              <SheetTitle>Keranjang</SheetTitle>
            </SheetHeader>
            {desktop ? null : cart}
          </SheetContent>
        </Sheet>
        <ResultDialog key={result?.orderId ?? "none"} result={result} onPaid={(orderNumber) => setResult((r) => (r ? { ...r, orderNumber } : r))} onClose={() => setResult(null)} />

        <Dialog open={picking !== null} onOpenChange={(open) => !open && setPicking(null)}>
          {/* Isi bergulir, tombol Tambah tetap terlihat di bawah walau pilihan banyak. */}
          <DialogContent className="flex max-h-[90svh] flex-col gap-0 overflow-hidden p-0 sm:max-w-lg">
            {picking ? (
              <ProductPicker
                key={picking.id}
                product={picking}
                onAdd={(line) => {
                  addLine(line);
                  setPicking(null);
                }}
              />
            ) : null}
          </DialogContent>
        </Dialog>
      </div>
    </PosLayout>
  );
}

/** Status sesi kas di bar alat kasir: terlihat sebelum kasir menerima uang. */
function CashStatus({ outletId, open }: { outletId: string; open: boolean }) {
  return (
    <Link
      href={`/pos/cash?outlet=${outletId}`}
      className={cn(
        "flex min-h-11 items-center gap-2 rounded-full border px-3 text-sm font-medium transition-colors",
        open ? "border-success/40 bg-success/10 text-success-strong hover:bg-success/15" : "border-destructive/40 bg-destructive/10 text-destructive-strong hover:bg-destructive/15",
      )}
    >
      <WalletIcon className="size-4" aria-hidden />
      {open ? "Kas terbuka" : "Kas belum dibuka"}
    </Link>
  );
}

function StoreStatus({ outletId, open }: { outletId: string; open: boolean }) {
  return (
    <ConfirmAction
      title={open ? "Tutup toko?" : "Buka toko?"}
      description={
        open
          ? "Menu dari QR meja, QR kasir, web, dan kiosk tidak bisa dibuka dan pelanggan tidak bisa memesan. Kasir tetap bisa mencatat pesanan."
          : "Pelanggan bisa kembali memesan lewat QR, web, dan kiosk."
      }
      confirmLabel={open ? "Tutup toko" : "Buka toko"}
      destructive={open}
      onConfirm={() => router.post("/pos/store-open", { outletId, isOpen: !open }, { preserveScroll: true })}
      trigger={
        <button
          type="button"
          className={cn(
            "flex min-h-11 items-center gap-2 rounded-full border px-3 text-sm font-medium transition-colors",
            open ? "border-success/40 bg-success/10 text-success-strong hover:bg-success/15" : "border-destructive/40 bg-destructive/10 text-destructive-strong hover:bg-destructive/15",
          )}
        >
          <StoreIcon className="size-4" aria-hidden />
          {open ? "Toko buka" : "Toko tutup"}
        </button>
      }
    />
  );
}

function estimateTotal(lines: PosLine[]) {
  return lines.reduce((sum, l) => {
    const priced = priceSelection(l.product, l.modifierIds);
    return sum + (priced.ok ? priced.unitPrice * l.quantity : 0);
  }, 0);
}

function ProductPicker({ product, onAdd }: { product: StorefrontProduct; onAdd: (line: Omit<PosLine, "key">) => void }) {
  const selection = useProductSelection(product);
  const { priced } = selection;

  return (
    <>
      <DialogHeader className="shrink-0 border-b p-4 pr-12">
        <DialogTitle className="text-lg">{product.name}</DialogTitle>
        <DialogDescription className="tabular-nums">{formatMenuPrice(product.price)}</DialogDescription>
      </DialogHeader>
      <div className="min-h-0 flex-1 overflow-y-auto overscroll-contain">
        {product.groups.map((group) => (
          <ModifierGroupField key={group.id} group={group} selected={selection.selected} onChange={(ids) => selection.setGroupSelection(group, ids)} />
        ))}
        <ItemNotesField value={selection.notes} onChange={selection.setNotes} />
      </div>
      <DialogFooter className="m-0 shrink-0 flex-row items-center gap-3 border-t bg-background p-4">
        <QuantityStepper value={selection.quantity} onChange={selection.setQuantity} large max={Number.MAX_SAFE_INTEGER} />
        <Button
          size="xl"
          className="flex-1"
          disabled={!priced.ok}
          onClick={() => onAdd({ product, modifierIds: selection.selected, quantity: selection.quantity, notes: selection.notes.trim() || null })}
        >
          {priced.ok ? `Tambah · ${formatRupiah(priced.unitPrice * selection.quantity)}` : priced.error}
        </Button>
      </DialogFooter>
    </>
  );
}

function PosCart({
  outletId,
  lines,
  itemCount,
  setLines,
  flash,
  canConfirmCash,
  cashSessionOpen,
  qrisEnabled,
  onPlaced,
}: {
  outletId: string;
  lines: PosLine[];
  itemCount: number;
  setLines: React.Dispatch<React.SetStateAction<PosLine[]>>;
  flash: { key: string; at: number } | null;
  canConfirmCash: boolean;
  cashSessionOpen: boolean;
  qrisEnabled: boolean;
  onPlaced: (result: Placed) => void;
}) {
  const [type, setType] = useState<OrderType>("takeaway");
  const [customerName, setCustomerName] = useState("");
  const [customerPhone, setCustomerPhone] = useState("");
  const [tableNumber, setTableNumber] = useState("");
  const [locationNote, setLocationNote] = useState("");
  const [deliveryAddress, setDeliveryAddress] = useState("");
  const [notes, setNotes] = useState("");
  // Pesanan lupa dicatat: tanggal mundur maks. 30 hari (dicek ulang server). Kosong = hari ini.
  const [orderDate, setOrderDate] = useState("");
  const [error, setError] = useState<string | null>(null);
  const [submitting, setSubmitting] = useState(false);
  const [tendered, setTendered] = useState("");
  const [method, setMethod] = useState<PayMethod>("cash");
  const qris = canConfirmCash && qrisEnabled && method === "qris";
  const [editingNote, setEditingNote] = useState<string | null>(null);
  // Satu key per isi keranjang: klik ganda atau retry tidak membuat order ganda.
  const idempotencyKey = useRef<string | null>(null);
  const total = estimateTotal(lines);
  const tenderedAmount = amountFromDigits(tendered);
  const cashValid = tenderedAmount !== null && Number.isInteger(tenderedAmount) && tenderedAmount >= total;
  const shortBy = tenderedAmount !== null && tenderedAmount < total ? total - tenderedAmount : null;
  const listRef = useRef<HTMLUListElement>(null);

  // Item yang baru ditambah digulir ke pandangan agar kasir melihatnya walau keranjang panjang.
  useEffect(() => {
    if (flash) listRef.current?.querySelector(`[data-key="${CSS.escape(flash.key)}"]`)?.scrollIntoView({ block: "nearest", behavior: "smooth" });
  }, [flash]);

  function changeLines(update: (current: PosLine[]) => PosLine[]) {
    idempotencyKey.current = null;
    setLines(update);
  }

  function setLineNotes(line: PosLine, value: string) {
    const next = value.trim() || null;
    setEditingNote(null);
    if (next === line.notes) return;
    changeLines((current) => mergeLine(current.filter((l) => l.key !== line.key), { ...line, notes: next }));
  }

  function reset() {
    idempotencyKey.current = null;
    setLines([]);
    setCustomerName("");
    setCustomerPhone("");
    setTableNumber("");
    setLocationNote("");
    setDeliveryAddress("");
    setNotes("");
    setOrderDate("");
    setError(null);
    setTendered("");
    setMethod("cash");
    setType("takeaway");
  }

  function submit(payNow: boolean) {
    idempotencyKey.current ??= crypto.randomUUID();
    const checkout = {
      idempotencyKey: idempotencyKey.current,
      type,
      customerName: customerName.trim() || undefined,
      customerPhone: type === "delivery" ? customerPhone.trim() || undefined : undefined,
      tableNumber: type === "dine_in" ? tableNumber.trim() || undefined : undefined,
      locationNote: type === "dine_in" ? locationNote.trim() || undefined : undefined,
      deliveryAddress: type === "delivery" ? deliveryAddress.trim() || undefined : undefined,
      notes: notes.trim() || undefined,
      orderDate: orderDate || undefined,
      paymentMethod: qris ? "qris" : "cash",
      lines: lines.map((l) => ({ productId: l.product.id, modifierIds: l.modifierIds, quantity: l.quantity, notes: l.notes ?? undefined })),
    };
    setError(null);
    setSubmitting(true);
    // Validasi lengkap di server (CheckoutInput). Hasil dibaca dari respons JSON, bukan flash
    // sesi, agar reload tab lain di sesi yang sama tidak menghilangkan nomor antrean/kembalian.
    // Bila koneksi putus, idempotency key tetap: kirim ulang menghasilkan order yang sama.
    postJson<Placed>("/pos/orders", { outletId, checkout, tenderedAmount: payNow ? tenderedAmount : null })
      .then((result) => {
        if (!result.ok) {
          if (result.error === ORDER_CONFLICT_MESSAGE) idempotencyKey.current = null;
          // Error tampil sekali, di dekat tombol bayar (pola umpan balik UX-1).
          setError(result.error);
          return;
        }
        reset();
        if (result.warning) toast.warning(result.warning);
        onPlaced(result);
      })
      .finally(() => setSubmitting(false));
  }

  return (
    <div className="flex h-full max-h-[calc(100svh-3.5rem)] flex-col lg:sticky lg:top-14 [@media(max-height:560px)]:overflow-y-auto">
      {/* pr-12: ruang untuk tombol tutup sheet di bawah lg. */}
      <div className="flex shrink-0 items-center justify-between gap-2 border-b py-2 pr-12 pl-4 lg:pr-3">
        <h2 className="font-semibold">
          Pesanan baru {itemCount ? <span className="font-normal text-muted-foreground">· {itemCount} item</span> : null}
        </h2>
        {lines.length ? (
          <ConfirmAction
            trigger={
              <Button size="sm" variant="ghost">
                Kosongkan
              </Button>
            }
            title="Kosongkan keranjang?"
            description="Semua item di keranjang akan dihapus."
            confirmLabel="Kosongkan"
            onConfirm={() => changeLines(() => [])}
          />
        ) : null}
      </div>

      {/* Tipe pesanan selalu terlihat: menentukan isian yang muncul dan sering diganti. */}
      <div className="shrink-0 border-b px-4 py-2">
        <div className="grid grid-cols-3 gap-1.5" role="group" aria-label="Tipe pesanan">
          {(["takeaway", "dine_in", "delivery"] as const).map((t) => (
            <button
              key={t}
              type="button"
              aria-pressed={type === t}
              onClick={() => {
                setType(t);
                setError(null);
              }}
              className={cn(
                "min-h-10 rounded-lg border px-1 text-sm font-medium pointer-coarse:min-h-11",
                type === t ? "border-espresso bg-espresso text-espresso-foreground" : "hover:border-foreground",
              )}
            >
              {ORDER_TYPE_LABELS[t]}
            </button>
          ))}
        </div>
      </div>

      {/* Item dan form satu area scroll; area bayar di bawah selalu terlihat. */}
      <div className="flex min-h-0 flex-1 flex-col overflow-y-auto overscroll-contain [@media(max-height:560px)]:flex-none [@media(max-height:560px)]:overflow-visible">
        <div className="grow px-4">
          {lines.length === 0 ? (
            <p className="py-10 text-center text-sm text-muted-foreground">Ketuk produk untuk menambahkan ke pesanan.</p>
          ) : (
            <ul ref={listRef} className="flex flex-col divide-y">
              {lines.map((line) => {
                const priced = priceSelection(line.product, line.modifierIds);
                return (
                  <li key={line.key} data-key={line.key} className="relative isolate flex flex-col gap-1 py-2">
                    {flash?.key === line.key ? (
                      <span key={flash.at} className="pointer-events-none absolute inset-y-0 -inset-x-4 -z-10 animate-out bg-brand-soft fill-mode-forwards fade-out duration-1000" aria-hidden />
                    ) : null}
                    {/* Satu baris per item (nama, jumlah, harga, hapus): lebih banyak item terlihat tanpa scroll. */}
                    <div className="flex items-center gap-1.5">
                      <div className="min-w-0 flex-1">
                        <p className="truncate text-sm font-medium">{line.product.name}</p>
                        <div className="flex items-center gap-1.5 text-xs text-muted-foreground">
                          {priced.ok && priced.modifiers.length ? (
                            <span className="truncate">{priced.modifiers.map((m) => `${m.name}${m.priceDelta ? ` (${formatPriceDelta(m.priceDelta)})` : ""}`).join(", ")}</span>
                          ) : null}
                          {editingNote === line.key ? null : (
                            <Button variant="ghost" size="xs" className="h-6 shrink-0 px-1 text-foreground" onClick={() => setEditingNote(line.key)} aria-label={`Catatan untuk ${line.product.name}`}>
                              <NotebookPenIcon /> Catatan
                            </Button>
                          )}
                        </div>
                        {line.notes && editingNote !== line.key ? <p className="truncate text-xs text-brand-strong italic">“{line.notes}”</p> : null}
                      </div>
                      <Button
                        size="icon-sm"
                        variant="outline"
                        aria-label={`Kurangi ${line.product.name}`}
                        onClick={() => changeLines((c) => c.flatMap((l) => (l.key !== line.key ? [l] : l.quantity > 1 ? [{ ...l, quantity: l.quantity - 1 }] : [])))}
                      >
                        <MinusIcon />
                      </Button>
                      <span className="min-w-8 px-1 text-center text-sm font-semibold tabular-nums" aria-label={`Jumlah ${line.quantity}`}>
                        {line.quantity}
                      </span>
                      <Button
                        size="icon-sm"
                        variant="outline"
                        aria-label={`Tambah ${line.product.name}`}
                        onClick={() => changeLines((c) => c.map((l) => (l.key === line.key ? { ...l, quantity: l.quantity + 1 } : l)))}
                      >
                        <PlusIcon />
                      </Button>
                      {/* Harga di antara tombol + dan hapus: jarak agar tidak salah tekan. */}
                      <span className="w-20 text-right text-sm font-semibold tabular-nums">{priced.ok ? formatRupiah(priced.unitPrice * line.quantity) : "—"}</span>
                      <Button size="icon-sm" variant="ghost" aria-label={`Hapus ${line.product.name}`} onClick={() => changeLines((c) => c.filter((l) => l.key !== line.key))}>
                        <Trash2Icon className="text-destructive" />
                      </Button>
                    </div>
                    {editingNote === line.key ? (
                      <form
                        className="flex gap-2"
                        onSubmit={(e) => {
                          e.preventDefault();
                          setLineNotes(line, String(new FormData(e.currentTarget).get("note") ?? ""));
                        }}
                      >
                        <Input name="note" defaultValue={line.notes ?? ""} maxLength={200} autoFocus placeholder="mis. less ice" aria-label={`Catatan ${line.product.name}`} />
                        <Button type="submit" variant="outline">
                          Simpan
                        </Button>
                      </form>
                    ) : null}
                  </li>
                );
              })}
            </ul>
          )}
        </div>

        <div className="flex shrink-0 flex-col gap-3 border-t p-4">
          {type === "delivery" ? (
            <div className="grid grid-cols-2 gap-2">
              <div className="flex flex-col gap-1">
                <Label htmlFor="pos-customer-name">Nama</Label>
                <Input id="pos-customer-name" value={customerName} onChange={(e) => setCustomerName(e.target.value)} maxLength={60} autoComplete="off" />
              </div>
              <div className="flex flex-col gap-1">
                <Label htmlFor="pos-customer-phone">Nomor telepon</Label>
                <Input
                  id="pos-customer-phone"
                  type="tel"
                  inputMode="tel"
                  value={customerPhone}
                  onChange={(e) => setCustomerPhone(e.target.value)}
                  maxLength={20}
                  autoComplete="off"
                  placeholder="0812xxxxxxx"
                />
              </div>
              <div className="col-span-2 flex flex-col gap-1">
                <Label htmlFor="pos-delivery-address">Alamat</Label>
                <Textarea
                  id="pos-delivery-address"
                  value={deliveryAddress}
                  onChange={(e) => setDeliveryAddress(e.target.value)}
                  maxLength={300}
                  rows={2}
                  autoComplete="off"
                  placeholder="Jalan, nomor, patokan"
                />
                <p className="text-xs text-muted-foreground">Ongkir & waktu antar dikonfirmasi langsung oleh outlet.</p>
              </div>
              <div className="col-span-2 flex flex-col gap-1">
                <Label htmlFor="pos-delivery-notes">Catatan (opsional)</Label>
                <Input id="pos-delivery-notes" value={notes} onChange={(e) => setNotes(e.target.value)} maxLength={300} />
              </div>
            </div>
          ) : (
            <div className="grid grid-cols-2 gap-2">
              <Input value={customerName} onChange={(e) => setCustomerName(e.target.value)} placeholder="Nama pelanggan" aria-label="Nama pelanggan" maxLength={60} />
              {type === "dine_in" ? (
                <>
                  <Input value={tableNumber} onChange={(e) => setTableNumber(e.target.value)} placeholder="No. meja" aria-label="Nomor meja" maxLength={30} />
                  <Input value={locationNote} onChange={(e) => setLocationNote(e.target.value)} placeholder="Lokasi/keterangan" aria-label="Lokasi atau keterangan" maxLength={100} />
                </>
              ) : null}
              <Input value={notes} onChange={(e) => setNotes(e.target.value)} placeholder="Catatan pesanan" aria-label="Catatan pesanan" maxLength={300} />
            </div>
          )}
          <div className="flex flex-col gap-1">
            <Label htmlFor="pos-order-date">Tanggal pesanan</Label>
            <Input
              id="pos-order-date"
              type="date"
              value={orderDate || localDate(0)}
              min={localDate(30)}
              max={localDate(0)}
              onChange={(e) => {
                idempotencyKey.current = null;
                setOrderDate(e.target.value === localDate(0) ? "" : e.target.value);
              }}
            />
            {orderDate ? (
              <p className="text-xs text-warning-strong">Dicatat untuk tanggal {orderDate}: struk, nomor antrean, dan laporan ikut tanggal ini.</p>
            ) : null}
          </div>
        </div>
      </div>

      <div className="flex shrink-0 flex-col gap-2.5 border-t bg-background px-4 py-3">
        <div className="flex items-baseline justify-between">
          <span className="text-base font-semibold">Total</span>
          <span className="text-xl font-bold tabular-nums" data-testid="cart-total">
            {formatRupiah(total)}
          </span>
        </div>
        {error ? (
          <p role="alert" className="flex items-start gap-2 rounded-lg bg-destructive/10 px-3 py-2 text-sm text-destructive-strong">
            <TriangleAlertIcon className="mt-0.5 size-4 shrink-0" aria-hidden />
            {error}
          </p>
        ) : null}
        {canConfirmCash && qrisEnabled ? (
          <div className="grid grid-cols-2 gap-1.5" role="group" aria-label="Metode bayar">
            {(["cash", "qris"] as const).map((m) => (
              <button
                key={m}
                type="button"
                aria-pressed={method === m}
                onClick={() => {
                  setMethod(m);
                  setError(null);
                }}
                className={cn(
                  "flex min-h-10 items-center justify-center gap-2 rounded-lg border text-sm font-medium pointer-coarse:min-h-11",
                  method === m ? "border-espresso bg-espresso text-espresso-foreground" : "hover:border-foreground",
                )}
              >
                {m === "cash" ? <BanknoteIcon className="size-4" aria-hidden /> : <QrCodeIcon className="size-4" aria-hidden />}
                {m === "cash" ? "Tunai" : "QRIS"}
              </button>
            ))}
          </div>
        ) : null}
        {qris ? (
          // QRIS tidak lewat laci kas, jadi tidak perlu sesi kas terbuka.
          <Button size="xl" disabled={lines.length === 0 || submitting} onClick={() => submit(false)}>
            {submitting ? <Loader2Icon className="animate-spin" /> : <QrCodeIcon />}
            {submitting ? "Memproses…" : "Tampilkan QRIS"}
          </Button>
        ) : canConfirmCash && !cashSessionOpen ? (
          <>
            <p className="rounded-lg bg-destructive/10 px-3 py-2 text-sm text-destructive-strong">
              Sesi kas belum dibuka.{" "}
              <Link href={`/pos/cash?outlet=${outletId}`} className="font-medium underline">
                Buka sesi kas
              </Link>{" "}
              untuk menerima uang tunai.
            </p>
            <Button variant="outline" size="lg" disabled={lines.length === 0 || submitting} onClick={() => submit(false)}>
              {submitting ? <Loader2Icon className="animate-spin" /> : null}
              Simpan, bayar nanti
            </Button>
          </>
        ) : canConfirmCash ? (
          <>
            {/* Diterima dan kembalian bersebelahan, tombol nominal satu baris: area bayar pendek, daftar item lebih lega. */}
            <div className="flex flex-col gap-1.5">
              <div className="grid grid-cols-2 gap-1.5">
                <div className="flex flex-col gap-1">
                  <Label htmlFor="pos-tendered">Uang tunai diterima</Label>
                  <MoneyInput id="pos-tendered" value={tendered} onValueChange={setTendered} className="h-11 text-lg font-semibold" placeholder="0" />
                </div>
                <div
                  className={cn(
                    "flex flex-col justify-center rounded-lg px-3 py-1",
                    cashValid ? "bg-success/10 text-success-strong" : shortBy !== null ? "bg-destructive/10 text-destructive-strong" : "bg-muted text-muted-foreground",
                  )}
                  aria-live="polite"
                >
                  <span className="text-xs font-semibold">{shortBy !== null ? "Uang kurang" : "Kembalian"}</span>
                  <span className="truncate text-xl font-bold tabular-nums" data-testid="change">
                    {cashValid ? formatRupiah(tenderedAmount! - total) : shortBy !== null ? formatRupiah(shortBy) : "—"}
                  </span>
                </div>
              </div>
              <div className="grid grid-cols-4 gap-1.5">
                <Button type="button" variant="outline" disabled={total === 0} onClick={() => setTendered(String(total))}>
                  Pas
                </Button>
                {tenderSuggestions(total).map((v) => (
                  <Button key={v} type="button" variant="outline" className="tabular-nums" onClick={() => setTendered(String(v))}>
                    {shortRupiah(v)}
                  </Button>
                ))}
              </div>
            </div>
            <Button variant="success" size="xl" disabled={lines.length === 0 || !cashValid || submitting} onClick={() => submit(true)}>
              {submitting ? <Loader2Icon className="animate-spin" /> : <BanknoteIcon />}
              {submitting ? "Memproses…" : "Bayar tunai & proses"}
            </Button>
            {/* Aksi sekunder diberi jarak agar tidak tertekan saat menekan tombol bayar. */}
            <Button variant="outline" className="mt-1" disabled={lines.length === 0 || submitting} onClick={() => submit(false)}>
              Simpan, bayar nanti
            </Button>
          </>
        ) : (
          <Button size="xl" disabled={lines.length === 0 || submitting} onClick={() => submit(false)}>
            {submitting ? <Loader2Icon className="animate-spin" /> : null}
            Simpan pesanan (bayar di kasir)
          </Button>
        )}
      </div>
    </div>
  );
}

/** Laptop: struk dicetak lewat iframe tersembunyi, kasir tetap di layar kasir. HP/tablet membuka
 *  tab struk karena print dari iframe tidak andal di browser mobile. */
function printReceipt(orderId: string) {
  const url = `/pos/orders/${orderId}/receipt?print=1`;
  if (/Android|iPhone|iPad|Mobile/i.test(navigator.userAgent)) {
    window.open(url, "_blank", "noopener");
    return;
  }
  document.getElementById("receipt-print-frame")?.remove();
  const frame = document.createElement("iframe");
  frame.id = "receipt-print-frame";
  frame.title = "Struk";
  frame.style.cssText = "position:fixed;right:0;bottom:0;width:0;height:0;border:0";
  frame.src = url;
  document.body.appendChild(frame);
}

/** Tanggal lokal perangkat (Y-m-d), `daysAgo` hari ke belakang. */
function localDate(daysAgo: number) {
  const d = new Date();
  d.setDate(d.getDate() - daysAgo);
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, "0")}-${String(d.getDate()).padStart(2, "0")}`;
}

function qrDataUrl(payload: string) {
  const qr = qrcode(0, "M");
  qr.addData(payload);
  qr.make();
  return qr.createDataURL(8, 4);
}

function ResultDialog({ result, onPaid, onClose }: { result: Placed | null; onPaid: (orderNumber: string) => void; onClose: () => void }) {
  const [confirming, setConfirming] = useState(false);
  const [qrisError, setQrisError] = useState<string | null>(null);
  const awaitingQris = result !== null && result.qris !== null && result.orderNumber === null;

  function confirmQris(orderId: string) {
    setQrisError(null);
    setConfirming(true);
    postJson<{ orderNumber: string }>(`/pos/orders/${orderId}/confirm-qris`, {})
      .then((r) => (r.ok ? onPaid(r.orderNumber) : setQrisError(r.error)))
      .finally(() => setConfirming(false));
  }

  return (
    <Dialog open={result !== null} onOpenChange={(open) => !open && onClose()}>
      <DialogContent className="sm:max-w-md">
        {result ? (
          <>
            <DialogHeader className="items-center text-center">
              {result.orderNumber ? <CheckCircle2Icon className="size-10 text-success" aria-hidden /> : null}
              <DialogTitle className="text-xl">
                {result.orderNumber ? "Pembayaran berhasil" : awaitingQris ? "Scan QRIS" : result.replayed ? "Pesanan sudah tersimpan" : "Pesanan disimpan"}
              </DialogTitle>
              <DialogDescription>
                {result.orderNumber
                  ? "Pesanan masuk antrean untuk dibuat."
                  : awaitingQris
                    ? "Tunjukkan QR ke pelanggan. Tekan konfirmasi setelah dana terlihat masuk."
                    : "Menunggu pembayaran di kasir. Nomor antrean diberikan setelah pembayaran dikonfirmasi."}
              </DialogDescription>
            </DialogHeader>
            <div className="flex flex-col items-center gap-3 py-2 text-center">
              <div>
                <p className="text-sm text-muted-foreground">{result.orderNumber ? "Nomor antrean" : "Kode pesanan"}</p>
                <p className="font-mono text-6xl font-black tracking-wider" data-testid="result-number">
                  {result.orderNumber ?? result.reference}
                </p>
              </div>
              {awaitingQris && result.qris ? (
                <img
                  src={result.qris.payload ? qrDataUrl(result.qris.payload) : (result.qris.imageUrl ?? undefined)}
                  alt="QRIS pembayaran"
                  className="w-full max-w-64 rounded-lg bg-white p-1"
                  data-testid="pos-qris"
                />
              ) : null}
              <p className={cn("tabular-nums", awaitingQris && "text-2xl font-bold")}>Total {formatRupiah(result.qris?.amount ?? result.total)}</p>
              {awaitingQris && result.qris?.amount ? (
                <p className="text-sm text-muted-foreground">Termasuk kode unik. Lunas terdeteksi otomatis; konfirmasi manual tetap bisa.</p>
              ) : null}
              {awaitingQris && !result.qris?.payload ? <p className="text-sm text-muted-foreground">Pelanggan mengetik nominal sendiri.</p> : null}
              {result.change !== null ? (
                <div className="w-full rounded-xl bg-success/10 px-4 py-3 text-success-strong">
                  <p className="text-sm font-semibold">Kembalian</p>
                  <p className="text-4xl font-bold tabular-nums" data-testid="result-change">
                    {formatRupiah(result.change)}
                  </p>
                </div>
              ) : null}
              {result.warning ? <p className="text-sm text-destructive-strong">{result.warning}</p> : null}
              {qrisError ? (
                <p role="alert" className="text-sm text-destructive-strong">
                  {qrisError}
                </p>
              ) : null}
            </div>
            <DialogFooter className="flex-col gap-2 sm:flex-col">
              {awaitingQris ? (
                <Button variant="success" size="xl" className="w-full" disabled={confirming} onClick={() => confirmQris(result.orderId)}>
                  {confirming ? <Loader2Icon className="animate-spin" /> : <CheckCircle2Icon />}
                  {confirming ? "Memproses…" : "Dana sudah masuk, proses"}
                </Button>
              ) : null}
              <Button variant="outline" size="lg" className="w-full" onClick={() => printReceipt(result.orderId)}>
                <PrinterIcon /> Cetak struk
              </Button>
              <Button size={awaitingQris ? "lg" : "xl"} variant={awaitingQris ? "ghost" : "default"} className="w-full" onClick={onClose}>
                {awaitingQris ? "Tutup, bayar nanti" : "Pesanan baru"}
              </Button>
              <Link href={`/pos/orders/${result.orderId}`} className={buttonVariants({ variant: "ghost", className: "w-full" })}>
                Lihat detail
              </Link>
            </DialogFooter>
          </>
        ) : null}
      </DialogContent>
    </Dialog>
  );
}

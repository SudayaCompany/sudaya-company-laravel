import { Head, router } from "@inertiajs/react";
import { useState } from "react";

import { Field, FormActions, FormError, FormSection, ToggleRow } from "@/components/form-layout";
import { MoneyInput } from "@/components/money-input";
import { PageHeader } from "@/components/page-header";
import { Checkbox } from "@/components/ui/checkbox";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { NativeSelect, NativeSelectOption } from "@/components/ui/native-select";
import { AdminLayout } from "@/layouts/admin-layout";
import { useInlineFlashError } from "@/lib/feedback";
import { cn } from "@/lib/utils";

type Item = {
  id: string;
  sku: string;
  name: string;
  kind: string;
  category: string | null;
  unit: string;
  minimumInput: string;
  purchasePrice: number | null;
  expiryDate: string | null;
  isActive: boolean;
  linkedProductIds: string[];
  hasMovements: boolean;
  stock: string;
};
type Props = {
  outlet: { id: string; name: string };
  units: { code: string; label: string }[];
  kinds: Record<string, string>;
  item: Item | null;
  products: { id: string; name: string; linkedItemId: string | null; linkedItemName: string | null }[];
};

const KIND_HINT: Record<string, string> = {
  raw_material: "Kopi, susu, sirup. Berkurang lewat stok keluar atau opname.",
  finished_good: "Kopi botol, snack. Bisa ditautkan ke menu agar terpotong otomatis saat terjual.",
  packaging: "Cup, sedotan, tisu, kantong.",
};

export default function InventoryItemForm({ outlet, units, kinds, item, products }: Props) {
  useInlineFlashError();
  const editing = item !== null;
  const [v, setV] = useState({
    sku: item?.sku ?? "",
    name: item?.name ?? "",
    kind: item?.kind ?? "raw_material",
    category: item?.category ?? "",
    unit: item?.unit ?? "g",
    minimum: item?.minimumInput ?? "",
    purchasePrice: item?.purchasePrice === null || item?.purchasePrice === undefined ? "" : String(item.purchasePrice),
    expiryDate: item?.expiryDate ?? "",
    openingStock: "",
    isActive: item?.isActive ?? true,
    productIds: item?.linkedProductIds ?? [],
  });
  const [pending, setPending] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const set = (key: keyof typeof v) => (e: React.ChangeEvent<HTMLInputElement | HTMLSelectElement>) => setV((s) => ({ ...s, [key]: e.target.value }));
  const toggleProduct = (id: string, checked: boolean) =>
    setV((s) => ({ ...s, productIds: checked ? [...s.productIds, id] : s.productIds.filter((p) => p !== id) }));

  function submit(e: React.FormEvent) {
    e.preventDefault();
    setError(null);
    const payload = { ...v, outletId: outlet.id, productIds: v.kind === "finished_good" ? v.productIds : [] };
    const options = {
      preserveScroll: true,
      onStart: () => setPending(true),
      onFinish: () => setPending(false),
      onFlash: (flash: Record<string, unknown>) => {
        if (typeof flash.error === "string") setError(flash.error);
      },
    };
    if (editing) router.put(`/admin/inventory/items/${item.id}`, payload, options);
    else router.post("/admin/inventory/items", payload, options);
  }

  const kindHint = KIND_HINT[v.kind];
  const backHref = `/admin/inventory?outlet=${outlet.id}`;

  return (
    <AdminLayout breadcrumbs={[{ label: "Stok", href: backHref }, { label: editing ? item.name : "Item baru" }]}>
      <Head title={editing ? `Ubah ${item.name}` : "Item stok baru"} />
      <PageHeader title={editing ? item.name : "Item stok baru"} description={editing ? `${outlet.name} · stok sekarang ${item.stock}` : outlet.name} />
      <form className="flex max-w-3xl flex-col gap-6" onSubmit={submit}>
        <FormSection title="Item">
          <div className="flex flex-col gap-1.5">
            <Label id="item-kind-label">Jenis</Label>
            <div className="inline-flex w-full rounded-lg border p-1 sm:w-fit" role="radiogroup" aria-labelledby="item-kind-label">
              {Object.entries(kinds).map(([value, label]) => (
                <button
                  key={value}
                  type="button"
                  role="radio"
                  aria-checked={v.kind === value}
                  onClick={() => setV((s) => ({ ...s, kind: value }))}
                  className={cn(
                    "min-h-9 flex-1 rounded-md px-3 text-sm font-medium transition-colors focus-visible:ring-3 focus-visible:ring-ring/50 focus-visible:outline-none pointer-coarse:min-h-11 sm:flex-none",
                    v.kind === value ? "bg-espresso text-espresso-foreground" : "text-muted-foreground hover:text-foreground",
                  )}
                >
                  {label}
                </button>
              ))}
            </div>
            {kindHint ? <p className="text-xs text-muted-foreground">{kindHint}</p> : null}
          </div>
          <div className="grid gap-4 sm:grid-cols-2">
            <Field label="Nama item" htmlFor="item-name">
              <Input id="item-name" value={v.name} onChange={set("name")} required maxLength={80} placeholder="Biji kopi arabika" />
            </Field>
            <Field label="Kategori" htmlFor="item-category" optional>
              <Input id="item-category" value={v.category} onChange={set("category")} maxLength={40} placeholder="Kopi, Susu, Kemasan" />
            </Field>
          </div>
        </FormSection>

        <FormSection title="Stok">
          <div className="grid gap-4 sm:grid-cols-2">
            <Field
              label="Satuan"
              htmlFor="item-unit"
              hint={editing && item.hasMovements && v.unit !== item.unit ? `Hanya label yang berganti: stok ${item.stock} jadi ${item.stock.replace(/\S+$/, v.unit)}.` : undefined}
            >
              <NativeSelect id="item-unit" className="w-full" value={v.unit} onChange={set("unit")}>
                {units.map((u) => (
                  <NativeSelectOption key={u.code} value={u.code}>
                    {u.label}
                  </NativeSelectOption>
                ))}
              </NativeSelect>
            </Field>
            <Field label={`Batas menipis (${v.unit})`} htmlFor="item-minimum" optional>
              <Input id="item-minimum" inputMode="decimal" value={v.minimum} onChange={set("minimum")} placeholder="0" />
            </Field>
            {editing ? null : (
              <Field label={`Stok sekarang (${v.unit})`} htmlFor="item-opening" optional>
                <Input id="item-opening" inputMode="decimal" value={v.openingStock} onChange={set("openingStock")} placeholder="0" />
              </Field>
            )}
            <Field label="Kedaluwarsa terdekat" htmlFor="item-expiry" optional>
              <Input id="item-expiry" type="date" value={v.expiryDate} onChange={set("expiryDate")} />
            </Field>
          </div>
        </FormSection>

        <FormSection title="Harga & kode">
          <div className="grid gap-4 sm:grid-cols-2">
            <Field label={`Harga beli per ${v.unit}`} htmlFor="item-price" optional hint="Ikut diperbarui tiap stok masuk pembelian.">
              <MoneyInput id="item-price" value={v.purchasePrice} onValueChange={(value) => setV((s) => ({ ...s, purchasePrice: value }))} placeholder="0" />
            </Field>
            <Field label="SKU" htmlFor="item-sku" optional={!editing}>
              <Input id="item-sku" value={v.sku} onChange={set("sku")} required={editing} maxLength={32} autoCapitalize="characters" placeholder={editing ? undefined : "Otomatis, mis. ITM-001"} />
            </Field>
          </div>
          {editing ? (
            <ToggleRow
              label="Item aktif"
              description={v.isActive ? undefined : "Tidak bisa dipakai stok masuk/keluar, dan menu tertautnya tampil Habis."}
              checked={v.isActive}
              onChange={(checked) => setV((s) => ({ ...s, isActive: checked }))}
            />
          ) : null}
        </FormSection>

        {v.kind === "finished_good" ? (
          <FormSection title="Menu yang memotong stok ini">
            {products.length === 0 ? (
              <p className="text-sm text-muted-foreground">Belum ada menu di brand outlet ini.</p>
            ) : (
              <ul className="grid gap-x-4 sm:grid-cols-2">
                {products.map((p) => {
                  const takenElsewhere = p.linkedItemId !== null && p.linkedItemId !== item?.id;
                  return (
                    <li key={p.id}>
                      <label className={cn("flex min-h-11 cursor-pointer items-center gap-3 text-sm", takenElsewhere && "cursor-not-allowed opacity-60")}>
                        <Checkbox
                          checked={v.productIds.includes(p.id)}
                          disabled={takenElsewhere}
                          onCheckedChange={(checked) => toggleProduct(p.id, checked === true)}
                          aria-label={`Tautkan ${p.name}`}
                        />
                        <span>
                          {p.name}
                          {takenElsewhere ? <span className="text-muted-foreground"> · dipakai {p.linkedItemName}</span> : null}
                        </span>
                      </label>
                    </li>
                  );
                })}
              </ul>
            )}
          </FormSection>
        ) : null}

        <FormError message={error} />
        <FormActions submitLabel={editing ? "Simpan" : "Tambah item"} pending={pending} cancelHref={backHref} />
      </form>
    </AdminLayout>
  );
}

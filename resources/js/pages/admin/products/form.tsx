import { Head, Link, router } from "@inertiajs/react";
import { ImagePlusIcon, TagsIcon, Trash2Icon } from "lucide-react";
import { useEffect, useRef, useState } from "react";
import { toast } from "sonner";

import { EmptyState } from "@/components/empty-state";
import { FormActions, FormError, ToggleRow } from "@/components/form-layout";
import { MoneyInput } from "@/components/money-input";
import { PageHeader } from "@/components/page-header";
import { Button, buttonVariants } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { NativeSelect, NativeSelectOption } from "@/components/ui/native-select";
import { Textarea } from "@/components/ui/textarea";
import { AdminLayout } from "@/layouts/admin-layout";
import { slugify } from "@/lib/catalog/slug";
import { useInlineFlashError } from "@/lib/feedback";

// Sama dengan server (MenuImages); di sini hanya untuk umpan balik cepat.
// Server mengompres otomatis (WebP, sisi terpanjang 1200 px); batas unggah 15 MB.
const MAX_IMAGE_BYTES = 15 * 1024 * 1024;
const IMAGE_TYPES = ["image/jpeg", "image/png", "image/webp"];

type Product = {
  id: string;
  name: string;
  slug: string;
  sku: string | null;
  categoryId: string;
  description: string | null;
  basePrice: number;
  isActive: boolean;
  isBestseller: boolean;
  modifierGroupIds: string[];
  imageUrl: string | null;
};

type Props = {
  brand: { id: string; name?: string };
  product: Product | null;
  categories: { id: string; name: string }[];
  modifierGroups: { id: string; name: string; summary: string }[];
};

export default function ProductFormPage({ brand, product, categories, modifierGroups }: Props) {
  const title = product ? product.name : "Produk baru";
  return (
    <AdminLayout breadcrumbs={[{ label: "Menu", href: "/admin/products" }, { label: product ? "Edit produk" : "Produk baru" }]}>
      <Head title={product ? "Edit produk" : "Produk baru"} />
      <PageHeader title={title} description={product ? undefined : brand.name} />
      {categories.length === 0 ? (
        <div className="flex flex-col items-center gap-4">
          <EmptyState icon={TagsIcon} title="Belum ada kategori" description="Setiap produk wajib masuk satu kategori." className="w-full" />
          <Link href="/admin/categories" className={buttonVariants()}>
            Buat kategori
          </Link>
        </div>
      ) : (
        <ProductForm brandId={brand.id} product={product} categories={categories} modifierGroups={modifierGroups} />
      )}
    </AdminLayout>
  );
}

function ProductForm({ brandId, product, categories, modifierGroups }: Omit<Props, "brand"> & { brandId: string }) {
  const [name, setName] = useState(product?.name ?? "");
  const [slug, setSlug] = useState(product?.slug ?? "");
  const [slugTouched, setSlugTouched] = useState(Boolean(product));
  const [price, setPrice] = useState(product ? String(product.basePrice) : "");
  const [isActive, setIsActive] = useState(product?.isActive ?? true);
  const [isBestseller, setIsBestseller] = useState(product?.isBestseller ?? false);
  const [preview, setPreview] = useState<string | null>(product?.imageUrl ?? null);
  const [removeImage, setRemoveImage] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [imageError, setImageError] = useState<string | null>(null);
  const [pending, setPending] = useState(false);
  const fileInput = useRef<HTMLInputElement>(null);
  // Error server tampil di atas form ini, jadi tidak perlu toast kedua.
  useInlineFlashError();

  // Lepas object URL preview lama agar tidak bocor memori.
  useEffect(() => {
    return () => {
      if (preview?.startsWith("blob:")) URL.revokeObjectURL(preview);
    };
  }, [preview]);

  function onPickImage(event: React.ChangeEvent<HTMLInputElement>) {
    const file = event.target.files?.[0];
    if (!file) return;
    if (!IMAGE_TYPES.includes(file.type)) {
      setImageError("Format foto harus JPG, PNG, atau WebP.");
      event.target.value = "";
      return;
    }
    if (file.size > MAX_IMAGE_BYTES) {
      setImageError("Ukuran foto maksimal 15 MB.");
      event.target.value = "";
      return;
    }
    setImageError(null);
    setPreview(URL.createObjectURL(file));
    setRemoveImage(false);
  }

  function onRemoveImage() {
    if (fileInput.current) fileInput.current.value = "";
    setPreview(null);
    setRemoveImage(true);
  }

  return (
    <form
      // Isian form tetap ada bila validasi server gagal (preserveState).
      onSubmit={(event) => {
        event.preventDefault();
        const data = new FormData(event.currentTarget);
        setError(null);
        router.post(product ? `/admin/products/${product.id}` : "/admin/products", data, {
          forceFormData: true,
          preserveState: true,
          preserveScroll: true,
          onStart: () => setPending(true),
          onFinish: () => setPending(false),
          onFlash: (flash) => setError((flash as { error?: string }).error ?? null),
        });
      }}
      className="grid gap-6 lg:grid-cols-[1fr_20rem]"
    >
      <input type="hidden" name="brandId" value={brandId} />
      <input type="hidden" name="removeImage" value={removeImage ? "1" : ""} />
      <input type="hidden" name="isActive" value={isActive ? "true" : "false"} />
      <input type="hidden" name="isBestseller" value={isBestseller ? "true" : "false"} />

      <div className="flex flex-col gap-5">
        <FormError message={error} />

        <div className="flex flex-col gap-2">
          <Label htmlFor="name">Nama produk</Label>
          <Input
            id="name"
            name="name"
            value={name}
            required
            minLength={2}
            maxLength={120}
            onChange={(e) => {
              setName(e.target.value);
              if (!slugTouched) setSlug(slugify(e.target.value));
            }}
          />
        </div>

        <details className="group order-last rounded-lg border px-3 py-2 open:pb-3">
          <summary className="flex min-h-9 cursor-pointer items-center text-sm font-medium text-muted-foreground select-none group-open:text-foreground">Kode & alamat link</summary>
        <div className="mt-3 grid gap-4 sm:grid-cols-2">
          <div className="flex flex-col gap-2">
            <Label htmlFor="slug">Alamat link (slug)</Label>
            <Input
              id="slug"
              name="slug"
              value={slug}
              maxLength={80}
              className="font-mono text-xs"
              onChange={(e) => {
                setSlug(e.target.value.toLowerCase());
                setSlugTouched(true);
              }}
            />
          </div>
          <div className="flex flex-col gap-2">
            <Label htmlFor="sku">
              SKU <span className="font-normal text-muted-foreground">opsional</span>
            </Label>
            <Input id="sku" name="sku" defaultValue={product?.sku ?? ""} maxLength={32} className="font-mono text-xs uppercase" placeholder="CF-LATTE" />
          </div>
        </div>
        </details>

        <div className="grid gap-4 sm:grid-cols-2">
          <div className="flex flex-col gap-2">
            <Label htmlFor="categoryId">Kategori</Label>
            <NativeSelect id="categoryId" name="categoryId" defaultValue={product?.categoryId ?? categories[0].id} required className="w-full">
              {categories.map((c) => (
                <NativeSelectOption key={c.id} value={c.id}>
                  {c.name}
                </NativeSelectOption>
              ))}
            </NativeSelect>
          </div>
          <div className="flex flex-col gap-2">
            <Label htmlFor="basePrice">Harga</Label>
            <input type="hidden" name="basePrice" value={price} />
            <MoneyInput id="basePrice" value={price} onValueChange={setPrice} required placeholder="0" />
            {price !== "" && Number(price) === 0 ? (
              <p className="text-xs text-muted-foreground">Rp0 tampil “Harga menyusul” dan belum bisa dipesan.</p>
            ) : null}
          </div>
        </div>

        <div className="flex flex-col gap-2">
          <Label htmlFor="description">
            Deskripsi <span className="font-normal text-muted-foreground">opsional</span>
          </Label>
          <Textarea
            id="description"
            name="description"
            defaultValue={product?.description ?? ""}
            maxLength={1000}
            rows={3}
            placeholder="Komposisi atau rasa, tampil di menu pelanggan"
          />
        </div>

        <fieldset className="grid gap-2">
          <legend className="mb-1 text-sm font-medium">Varian & tambahan</legend>
          {modifierGroups.length === 0 ? (
            <p className="text-sm text-muted-foreground">
              Belum ada grup pilihan.{" "}
              <Link href="/admin/modifiers" className="underline">
                Buat di menu Varian & tambahan
              </Link>
              .
            </p>
          ) : (
            <div className="grid gap-2 sm:grid-cols-2">
              {modifierGroups.map((group) => (
                <label key={group.id} className="flex cursor-pointer items-start gap-2 rounded-lg border p-3 text-sm has-checked:border-primary">
                  <input
                    type="checkbox"
                    name="modifierGroupIds[]"
                    value={group.id}
                    defaultChecked={product?.modifierGroupIds.includes(group.id)}
                    className="mt-0.5 accent-primary"
                  />
                  <span>
                    <span className="font-medium">{group.name}</span>
                    <span className="block text-xs text-muted-foreground">{group.summary}</span>
                  </span>
                </label>
              ))}
            </div>
          )}
        </fieldset>
      </div>

      <aside className="flex flex-col gap-5">
        <div className="flex flex-col gap-2">
          <Label htmlFor="image">Foto menu</Label>
          <div className="relative aspect-square overflow-hidden rounded-xl border bg-muted">
            {preview ? (
              <img src={preview} alt="Preview foto menu" className="size-full object-cover" />
            ) : (
              <button
                type="button"
                onClick={() => fileInput.current?.click()}
                className="flex size-full flex-col items-center justify-center gap-2 text-muted-foreground transition-colors hover:text-foreground focus-visible:ring-3 focus-visible:ring-ring/50 focus-visible:outline-none"
              >
                <ImagePlusIcon className="size-8" aria-hidden />
                <span className="text-sm font-medium">Pilih foto</span>
                <span className="text-xs">JPG, PNG, WebP · maks 15 MB</span>
              </button>
            )}
          </div>
          <input
            ref={fileInput}
            id="image"
            name="image"
            type="file"
            accept={IMAGE_TYPES.join(",")}
            className="sr-only"
            onChange={onPickImage}
            aria-invalid={imageError ? true : undefined}
            aria-describedby={imageError ? "image-error" : undefined}
          />
          {imageError ? (
            <p id="image-error" role="alert" className="text-sm text-destructive-strong">
              {imageError}
            </p>
          ) : null}
          {preview ? (
            <div className="flex gap-2">
              <Button type="button" variant="outline" className="flex-1" onClick={() => fileInput.current?.click()}>
                Ganti foto
              </Button>
              <Button type="button" variant="ghost" onClick={onRemoveImage} aria-label="Hapus foto">
                <Trash2Icon />
              </Button>
            </div>
          ) : null}
        </div>

        <div className="flex flex-col divide-y">
          <ToggleRow label="Tampil di menu pelanggan" description={isActive ? undefined : "Disembunyikan dari pelanggan."} checked={isActive} onChange={setIsActive} />
          <ToggleRow label="Bestseller" checked={isBestseller} onChange={setIsBestseller} />
        </div>
      </aside>

      <div className="lg:col-span-2">
        <FormActions submitLabel={product ? "Simpan" : "Tambah produk"} pending={pending} cancelHref="/admin/products" />
      </div>
    </form>
  );
}

import { Link } from "@inertiajs/react";
import { Loader2Icon } from "lucide-react";

import { Button, buttonVariants } from "@/components/ui/button";
import { Label } from "@/components/ui/label";
import { Switch } from "@/components/ui/switch";
import { cn } from "@/lib/utils";

/**
 * Pola form admin (UX 8 Desember 2026): seksi bertajuk tanpa kartu bertumpuk, label menandai
 * "opsional" sendiri, petunjuk hanya untuk akibat yang tidak terlihat, tombol simpan selalu terjangkau.
 */
export function FormSection({ title, children, className }: { title: string; children: React.ReactNode; className?: string }) {
  return (
    <section className={cn("flex flex-col gap-4 border-t pt-6 first:border-t-0 first:pt-0", className)}>
      <h2 className="text-base font-semibold">{title}</h2>
      {children}
    </section>
  );
}

export function Field({
  label,
  htmlFor,
  optional,
  hint,
  className,
  children,
}: {
  label: string;
  htmlFor: string;
  optional?: boolean;
  /** Hanya untuk akibat yang tidak terlihat dari label; bukan pengulangan label. */
  hint?: string;
  className?: string;
  children: React.ReactNode;
}) {
  return (
    <div className={cn("flex flex-col gap-1.5", className)}>
      <Label htmlFor={htmlFor}>
        {label}
        {optional ? <span className="font-normal text-muted-foreground">opsional</span> : null}
      </Label>
      {children}
      {hint ? <p className="text-xs text-muted-foreground">{hint}</p> : null}
    </div>
  );
}

/** Saklar ya/tidak satu baris; keterangan hanya bila akibatnya tidak jelas dari judul. */
export function ToggleRow({ label, description, checked, onChange }: { label: string; description?: string; checked: boolean; onChange: (checked: boolean) => void }) {
  return (
    <label className="flex min-h-11 cursor-pointer items-center justify-between gap-4 py-1">
      <span className="flex flex-col gap-0.5">
        <span className="text-sm font-medium">{label}</span>
        {description ? <span className="text-xs text-muted-foreground">{description}</span> : null}
      </span>
      <Switch checked={checked} onCheckedChange={onChange} aria-label={label} />
    </label>
  );
}

export function FormError({ message }: { message: string | null }) {
  if (!message) return null;
  return (
    <p role="alert" className="rounded-lg bg-destructive/10 p-3 text-sm text-destructive-strong">
      {message}
    </p>
  );
}

/** Bar aksi menempel di bawah layar: form panjang tidak perlu digulir ke akhir untuk menyimpan. */
export function FormActions({ submitLabel, pending, cancelHref }: { submitLabel: string; pending: boolean; cancelHref: string }) {
  return (
    <div className="sticky bottom-0 z-10 mt-2 flex items-center justify-end gap-2 border-t bg-background py-3 print:hidden">
      <Link href={cancelHref} className={buttonVariants({ variant: "ghost", size: "lg" })}>
        Batal
      </Link>
      <Button type="submit" size="lg" disabled={pending} className="min-w-32">
        {pending ? <Loader2Icon className="animate-spin" aria-hidden /> : null}
        {submitLabel}
      </Button>
    </div>
  );
}

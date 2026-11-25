import { Head, useForm } from "@inertiajs/react";
import { KeyRoundIcon, Loader2Icon } from "lucide-react";

import { AuthLayout } from "@/components/auth-layout";
import { Button } from "@/components/ui/button";

// Token dipakai saat tombol ditekan, bukan saat link dibuka (preview chat ikut membuka link).
export default function Confirm({ token, next }: { token: string; next: string }) {
  const form = useForm({ token, next });

  return (
    <AuthLayout>
      <Head title="Aktifkan akun" />
      <div className="flex flex-col gap-1.5">
        <h1 className="text-2xl font-semibold tracking-tight">Aktifkan akun Sudaya</h1>
        <p className="text-sm text-muted-foreground">Tekan tombol di bawah untuk lanjut membuat password.</p>
      </div>
      <form
        onSubmit={(event) => {
          event.preventDefault();
          form.post("/auth/confirm");
        }}
      >
        <Button type="submit" size="lg" className="w-full" disabled={form.processing}>
          {form.processing ? <Loader2Icon className="animate-spin" /> : <KeyRoundIcon />}
          {form.processing ? "Memproses…" : "Lanjutkan"}
        </Button>
      </form>
    </AuthLayout>
  );
}

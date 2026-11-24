import { CopyIcon } from "lucide-react";
import { toast } from "sonner";

import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";

/** Link undangan/reset sekali pakai (hanya tampil sekali, tidak disimpan di halaman lain). */
export function OneTimeLink({ title, url }: { title: string; url: string }) {
  async function copy() {
    try {
      await navigator.clipboard.writeText(url);
      toast.success("Link disalin.");
    } catch {
      toast.error("Gagal menyalin. Salin manual dari kolom di atas.");
    }
  }

  return (
    <div className="flex flex-col gap-2 rounded-lg border border-brand/40 bg-brand/5 p-3 text-sm">
      <p className="font-medium">{title} (hanya ditampilkan sekali)</p>
      <p className="text-xs text-muted-foreground">
        Kirim langsung ke staf lewat kanal pribadi. Link hanya bisa dipakai sekali dan kedaluwarsa
        sesuai pengaturan sistem login.
      </p>
      <div className="flex gap-2">
        <Input readOnly value={url} aria-label={title} className="font-mono text-xs" />
        <Button type="button" variant="outline" onClick={copy}>
          <CopyIcon /> Salin
        </Button>
      </div>
    </div>
  );
}

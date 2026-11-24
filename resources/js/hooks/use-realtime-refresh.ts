import { router } from "@inertiajs/react";
import { useEffect, useState } from "react";

export type RealtimeState = "connecting" | "live" | "polling";

/** Jeda cek versi sinyal. Satu request kecil tanpa sesi (lookup satu baris). */
const SIGNAL_MS = 3_000;

/**
 * Mengecek versi sinyal topik (tanpa data) di /api/signal; bila berubah, props halaman
 * dimuat ulang lewat server, sehingga data tetap diambil lewat jalur yang memeriksa izin.
 * Jika sinyal gagal dicek, halaman dimuat ulang penuh setiap `pollMs` sampai pulih.
 *
 * Setelah halaman ditinggalkan semuanya berhenti total; timer yang tertinggal dulu membuat
 * halaman berikutnya (mis. Kas setelah Pesanan masuk) dimuat ulang terus, antrean request
 * menumpuk, dan menu terasa macet. Muat ulang juga tidak pernah bertumpuk: sinyal yang
 * datang saat masih memuat digabung menjadi satu muat ulang berikutnya.
 */
export function useRealtimeRefresh(topic: string | null, only: string[], pollMs = 15_000): RealtimeState {
  const [state, setState] = useState<RealtimeState>("connecting");
  const onlyKey = only.join(",");

  useEffect(() => {
    if (!topic) return;
    let disposed = false;
    let pollTimer: ReturnType<typeof setInterval> | null = null;
    let refreshTimer: ReturnType<typeof setTimeout> | null = null;
    let loading = false;
    let again = false;

    const reload = () => {
      refreshTimer = null;
      if (disposed) return;
      if (loading) {
        again = true;
        return;
      }
      loading = true;
      router.reload({
        only: onlyKey.split(","),
        onFinish: () => {
          loading = false;
          if (again && !disposed) {
            again = false;
            refresh();
          }
        },
      });
    };
    // Gabungkan beberapa sinyal beruntun menjadi satu muat ulang.
    const refresh = () => {
      if (disposed) return;
      if (refreshTimer) clearTimeout(refreshTimer);
      refreshTimer = setTimeout(reload, 250);
    };
    const startPolling = () => {
      if (disposed || pollTimer) return;
      setState("polling");
      pollTimer = setInterval(refresh, pollMs);
    };
    const stopPolling = () => {
      if (pollTimer) clearInterval(pollTimer);
      pollTimer = null;
    };
    let signalTimer: ReturnType<typeof setTimeout> | null = null;
    let version: number | null = null;
    const controller = new AbortController();

    const check = async () => {
      signalTimer = null;
      try {
        const response = await fetch(`/api/signal?topic=${encodeURIComponent(topic)}`, {
          cache: "no-store",
          headers: { Accept: "application/json" },
          signal: controller.signal,
        });
        if (!response.ok) throw new Error(String(response.status));
        const next = Number((await response.json()).version);
        if (disposed) return;
        stopPolling();
        setState("live");
        // Sinyal pertama juga memuat ulang: tangkap perubahan yang terjadi selama menyambung.
        if (version !== next) refresh();
        version = next;
      } catch {
        if (disposed) return;
        startPolling();
      }
      if (!disposed) signalTimer = setTimeout(check, SIGNAL_MS);
    };

    const dispose = () => {
      disposed = true;
      controller.abort();
      if (signalTimer) clearTimeout(signalTimer);
      if (refreshTimer) clearTimeout(refreshTimer);
      refreshTimer = null;
      stopPolling();
    };

    void check();
    return dispose;
  }, [topic, onlyKey, pollMs]);

  return topic ? state : "polling";
}

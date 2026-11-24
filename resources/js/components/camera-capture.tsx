import { CameraIcon, Loader2Icon, TriangleAlertIcon } from "lucide-react";
import { useEffect, useRef, useState } from "react";

import { Button } from "@/components/ui/button";
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from "@/components/ui/dialog";

/** Kamera langsung di browser (HP dan laptop), tanpa memilih file. */
export function cameraSupported(): boolean {
  return typeof navigator !== "undefined" && !!navigator.mediaDevices?.getUserMedia;
}

export function CameraCapture({
  open,
  onOpenChange,
  onCapture,
  onFallback,
  title,
}: {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  onCapture: (file: File) => void;
  /** Dipanggil bila kamera tidak bisa dibuka: kembali ke kamera bawaan perangkat. */
  onFallback: () => void;
  title: string;
}) {
  const video = useRef<HTMLVideoElement | null>(null);
  const [stream, setStream] = useState<MediaStream | null>(null);
  const [ready, setReady] = useState(false);
  const [error, setError] = useState<string | null>(null);

  // Elemen video di dialog bisa muncul sebelum atau sesudah kamera siap: pasang stream di keduanya.
  const attach = (el: HTMLVideoElement | null) => {
    video.current = el;
    if (el && stream && el.srcObject !== stream) {
      el.srcObject = stream;
      void el.play().catch(() => undefined);
    }
  };

  useEffect(() => {
    if (!open) return;
    let stream: MediaStream | null = null;
    let cancelled = false;
    setReady(false);
    setError(null);
    navigator.mediaDevices
      .getUserMedia({ video: { facingMode: "user", width: { ideal: 1280 }, height: { ideal: 960 } }, audio: false })
      .then((s) => {
        if (cancelled) return s.getTracks().forEach((t) => t.stop());
        stream = s;
        setStream(s);
      })
      .catch((e: unknown) => {
        if (cancelled) return;
        const name = e instanceof DOMException ? e.name : "";
        setError(
          name === "NotAllowedError"
            ? "Izin kamera ditolak. Izinkan kamera untuk situs ini di pengaturan browser, lalu coba lagi."
            : name === "NotFoundError"
              ? "Kamera tidak ditemukan di perangkat ini."
              : "Kamera tidak bisa dibuka. Tutup aplikasi lain yang sedang memakai kamera, lalu coba lagi.",
        );
      });
    // Kamera selalu dimatikan saat dialog ditutup.
    return () => {
      cancelled = true;
      stream?.getTracks().forEach((t) => t.stop());
      setStream(null);
    };
  }, [open]);

  function shoot() {
    const v = video.current;
    if (!v || !v.videoWidth) return;
    const canvas = document.createElement("canvas");
    canvas.width = v.videoWidth;
    canvas.height = v.videoHeight;
    // Hasil dicerminkan seperti pratinjau, supaya foto sama persis dengan yang dilihat saat memotret.
    const ctx = canvas.getContext("2d")!;
    ctx.translate(canvas.width, 0);
    ctx.scale(-1, 1);
    ctx.drawImage(v, 0, 0);
    canvas.toBlob(
      (blob) => {
        if (!blob) return;
        onCapture(new File([blob], "kamera.jpg", { type: "image/jpeg" }));
        onOpenChange(false);
      },
      "image/jpeg",
      0.9,
    );
  }

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent className="sm:max-w-md">
        <DialogHeader>
          <DialogTitle>{title}</DialogTitle>
          <DialogDescription>Posisikan wajah di tengah, di tempat terang, lalu tekan Potret.</DialogDescription>
        </DialogHeader>
        {error ? (
          <div className="flex flex-col gap-3">
            <p role="alert" className="flex items-start gap-2 rounded-lg bg-destructive/10 p-3 text-sm text-destructive-strong">
              <TriangleAlertIcon className="mt-0.5 size-4 shrink-0" aria-hidden /> {error}
            </p>
            <Button
              variant="outline"
              onClick={() => {
                onOpenChange(false);
                onFallback();
              }}
            >
              <CameraIcon aria-hidden /> Pakai kamera bawaan perangkat
            </Button>
          </div>
        ) : (
          <div className="flex flex-col gap-3">
            <div className="relative aspect-3/4 overflow-hidden rounded-2xl bg-black sm:aspect-4/3">
              <video
                ref={attach}
                playsInline
                muted
                onLoadedMetadata={() => setReady(true)}
                className="size-full -scale-x-100 object-cover"
                aria-label="Pratinjau kamera"
              />
              {!ready ? (
                <Loader2Icon className="absolute inset-0 m-auto size-8 animate-spin text-white motion-reduce:animate-none" aria-hidden />
              ) : null}
            </div>
            <Button size="xl" disabled={!ready} onClick={shoot}>
              <CameraIcon aria-hidden /> Potret
            </Button>
          </div>
        )}
      </DialogContent>
    </Dialog>
  );
}

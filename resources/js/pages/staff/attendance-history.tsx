import { router } from "@inertiajs/react";
import { CalendarClockIcon, ClipboardPenIcon, Loader2Icon } from "lucide-react";
import { useState } from "react";

import { EmptyState } from "@/components/empty-state";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { NativeSelect, NativeSelectOption } from "@/components/ui/native-select";
import { Textarea } from "@/components/ui/textarea";
import { StaffShell } from "@/layouts/staff-shell";
import { formatMinutes } from "@/lib/attendance";
import { useInlineFlashError } from "@/lib/feedback";

type Row = { id: string; businessDate: string; checkInAt: string | null; checkOutAt: string | null; workingMinutes: number | null; manual: boolean };
type Props = { month: string; timezone: string; rows: Row[]; totals: { days: number; minutes: number } };

function formatter(options: Intl.DateTimeFormatOptions, timeZone?: string) {
  try {
    return new Intl.DateTimeFormat("id-ID", { ...options, timeZone });
  } catch {
    return new Intl.DateTimeFormat("id-ID", options);
  }
}

export default function AttendanceHistory({ month, timezone, rows, totals }: Props) {
  const time = formatter({ hour: "2-digit", minute: "2-digit" }, timezone);
  const day = formatter({ weekday: "long", day: "numeric", month: "long" }, "UTC");
  const clock = (iso: string | null) => (iso ? time.format(new Date(iso)) : "—");
  const openSessions = rows.filter((r) => r.checkOutAt === null);
  const closedSessions = rows.filter((r) => r.checkOutAt !== null);

  return (
    <StaffShell title="Riwayat absen">
      <div className="flex flex-wrap items-end justify-between gap-3">
        <div>
          <h1 className="text-xl font-semibold">Riwayat absen</h1>
          <p className="text-sm text-muted-foreground">
            {totals.days} hari hadir · {formatMinutes(totals.minutes)}
          </p>
        </div>
        <div className="flex flex-col gap-1.5">
          <Label htmlFor="history-month">Bulan</Label>
          <Input
            id="history-month"
            type="month"
            value={month}
            className="w-44"
            onChange={(e) => e.target.value && router.get("/staff/attendance/history", { month: e.target.value }, { preserveScroll: true, replace: true })}
          />
        </div>
      </div>

      <CorrectionDialog openSessions={openSessions} closedSessions={closedSessions} clock={clock} day={day} />

      {rows.length === 0 ? (
        <EmptyState icon={CalendarClockIcon} title="Belum ada absen di bulan ini" description="Absen masuk dan pulang akan tercatat di sini." />
      ) : (
        <ul className="flex flex-col gap-2">
          {rows.map((r) => (
            <li key={r.id} className="flex flex-col gap-1 rounded-xl border bg-card p-3 text-sm">
              <div className="flex items-center justify-between gap-3">
                <span className="font-medium">{day.format(new Date(`${r.businessDate}T00:00:00Z`))}</span>
                <span className="text-muted-foreground">{formatMinutes(r.workingMinutes)}</span>
              </div>
              <div className="flex items-center justify-between gap-3 text-muted-foreground">
                <span>
                  Masuk {clock(r.checkInAt)} · Pulang {r.checkOutAt ? clock(r.checkOutAt) : <span className="text-warning-strong">belum absen pulang</span>}
                </span>
                {r.manual ? <Badge variant="secondary">Koreksi</Badge> : null}
              </div>
            </li>
          ))}
        </ul>
      )}
    </StaffShell>
  );
}

type Kind = "missing_attendance" | "missing_check_out" | "extra_hours";

/**
 * Pengajuan koreksi: lupa absen (masuk + pulang), lupa absen pulang, atau tambahan jam kerja
 * (masih bekerja setelah absen pulang; absen masuk hanya sekali per hari). Disetujui Manager/Owner.
 */
function CorrectionDialog({
  openSessions,
  closedSessions,
  clock,
  day,
}: {
  openSessions: Row[];
  closedSessions: Row[];
  clock: (iso: string | null) => string;
  day: Intl.DateTimeFormat;
}) {
  useInlineFlashError();
  // Dari tombol "Ajukan tambahan jam kerja" di halaman Absen: dialog langsung terbuka di jenis itu.
  const wantsExtra = typeof window !== "undefined" && new URLSearchParams(window.location.search).has("extra") && closedSessions.length > 0;
  const [open, setOpen] = useState(wantsExtra);
  const [kind, setKind] = useState<Kind>(wantsExtra ? "extra_hours" : openSessions.length > 0 ? "missing_check_out" : "missing_attendance");
  const sessions = kind === "extra_hours" ? closedSessions : openSessions;
  const [attendanceId, setAttendanceId] = useState((wantsExtra ? closedSessions : openSessions)[0]?.id ?? "");
  const [checkIn, setCheckIn] = useState("");
  const [checkOut, setCheckOut] = useState("");
  const [reason, setReason] = useState("");
  const [pending, setPending] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const missingOut = kind !== "missing_attendance";
  const valid = reason.trim().length >= 3 && checkOut !== "" && (missingOut ? attendanceId !== "" : checkIn !== "");
  const chooseKind = (next: Kind) => {
    setKind(next);
    setAttendanceId((next === "extra_hours" ? closedSessions : openSessions)[0]?.id ?? "");
  };

  function submit(e: React.FormEvent) {
    e.preventDefault();
    setError(null);
    router.post(
      "/staff/attendance/corrections",
      { kind, attendanceId: missingOut ? attendanceId : null, checkIn: missingOut ? null : checkIn, checkOut, reason },
      {
        preserveScroll: true,
        onStart: () => setPending(true),
        onFinish: () => setPending(false),
        onFlash: (flash) => {
          const f = flash as { success?: string; error?: string };
          if (f.error) setError(f.error);
          if (f.success) {
            setOpen(false);
            setReason("");
            setCheckIn("");
            setCheckOut("");
          }
        },
      },
    );
  }

  return (
    <>
      <Button variant="outline" size="lg" className="w-full" onClick={() => setOpen(true)}>
        <ClipboardPenIcon aria-hidden /> Ajukan koreksi absen
      </Button>
      <Dialog open={open} onOpenChange={setOpen}>
        <DialogContent className="sm:max-w-md">
          <DialogHeader>
            <DialogTitle>Ajukan koreksi absen</DialogTitle>
            <DialogDescription>Untuk lupa absen, GPS bermasalah, atau masih bekerja setelah absen pulang. Berlaku setelah disetujui Manager atau Owner.</DialogDescription>
          </DialogHeader>
          <form id="correction-form" className="flex flex-col gap-4" onSubmit={submit}>
            <div className="flex flex-col gap-1.5">
              <Label htmlFor="correction-kind">Jenis koreksi</Label>
              <NativeSelect id="correction-kind" className="w-full" value={kind} onChange={(e) => chooseKind(e.target.value as Kind)}>
                <NativeSelectOption value="missing_attendance">Lupa absen (masuk dan pulang)</NativeSelectOption>
                <NativeSelectOption value="missing_check_out" disabled={openSessions.length === 0}>
                  Lupa absen pulang
                </NativeSelectOption>
                <NativeSelectOption value="extra_hours" disabled={closedSessions.length === 0}>
                  Tambahan jam kerja (masih bekerja setelah absen pulang)
                </NativeSelectOption>
              </NativeSelect>
            </div>
            {missingOut ? (
              <div className="flex flex-col gap-1.5">
                <Label htmlFor="correction-session">{kind === "extra_hours" ? "Sesi yang diperpanjang" : "Sesi yang belum absen pulang"}</Label>
                <NativeSelect id="correction-session" className="w-full" value={attendanceId} onChange={(e) => setAttendanceId(e.target.value)}>
                  {sessions.map((s) => (
                    <NativeSelectOption key={s.id} value={s.id}>
                      {day.format(new Date(`${s.businessDate}T00:00:00Z`))}, masuk {clock(s.checkInAt)}
                      {s.checkOutAt ? `, pulang ${clock(s.checkOutAt)}` : ""}
                    </NativeSelectOption>
                  ))}
                </NativeSelect>
              </div>
            ) : (
              <div className="flex flex-col gap-1.5">
                <Label htmlFor="correction-in">Jam masuk</Label>
                <Input id="correction-in" type="datetime-local" value={checkIn} onChange={(e) => setCheckIn(e.target.value)} required />
              </div>
            )}
            <div className="flex flex-col gap-1.5">
              <Label htmlFor="correction-out">{kind === "extra_hours" ? "Jam selesai bekerja" : "Jam pulang"}</Label>
              <Input id="correction-out" type="datetime-local" value={checkOut} onChange={(e) => setCheckOut(e.target.value)} required />
            </div>
            <div className="flex flex-col gap-1.5">
              <Label htmlFor="correction-reason">Alasan</Label>
              <Textarea id="correction-reason" value={reason} maxLength={300} onChange={(e) => setReason(e.target.value)} placeholder="Mis. HP mati saat jam pulang" />
              <p className="text-xs text-muted-foreground">Wajib, minimal 3 karakter.</p>
            </div>
            {error ? (
              <p role="alert" className="rounded-lg bg-destructive/10 p-3 text-sm text-destructive-strong">
                {error}
              </p>
            ) : null}
          </form>
          <DialogFooter>
            <Button variant="outline" onClick={() => setOpen(false)} disabled={pending}>
              Batal
            </Button>
            <Button type="submit" form="correction-form" disabled={!valid || pending}>
              {pending ? <Loader2Icon className="animate-spin" aria-hidden /> : null}
              Kirim koreksi
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </>
  );
}

import { router } from "@inertiajs/react";
import { CalendarClockIcon, ClipboardPenIcon, Loader2Icon, LogInIcon, LogOutIcon } from "lucide-react";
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
import { formatDateRange, formatMinutes, workDayNote, type WorkDay } from "@/lib/attendance";
import { useInlineFlashError } from "@/lib/feedback";
import { cn } from "@/lib/utils";

type Row = { id: string; businessDate: string; checkInAt: string | null; checkOutAt: string | null; workingMinutes: number | null; manual: boolean; day: WorkDay };
type Props = {
  /** Periode rekap: bulan tempat cut off-nya jatuh. */
  month: string;
  from: string;
  to: string;
  timezone: string;
  rows: Row[];
  minMinutes: number;
  totals: { days: number; minutes: number; minMinutes: number; extraMinutes: number; shortMinutes: number; lateDays: number; lateMinutes: number };
};

/** Sesi lebih lama dari ini berarti lupa absen pulang dan baru ditutup keesokan harinya (AttendanceEngine::MAX_OPEN_HOURS). */
const MAX_SESSION_MINUTES = 16 * 60;

function formatter(options: Intl.DateTimeFormatOptions, timeZone?: string) {
  try {
    return new Intl.DateTimeFormat("id-ID", { ...options, timeZone });
  } catch {
    return new Intl.DateTimeFormat("id-ID", options);
  }
}

export default function AttendanceHistory({ month, from, to, timezone, rows, minMinutes, totals }: Props) {
  const time = formatter({ hour: "2-digit", minute: "2-digit" }, timezone);
  const day = formatter({ weekday: "long", day: "numeric", month: "long" }, "UTC");
  const clock = (iso: string | null) => (iso ? time.format(new Date(iso)) : "—");
  const openSessions = rows.filter((r) => r.checkOutAt === null || (r.workingMinutes ?? 0) > MAX_SESSION_MINUTES);
  const closedSessions = rows.filter((r) => r.checkOutAt !== null);

  return (
    <StaffShell title="Riwayat absen">
      <div className="flex flex-wrap items-end justify-between gap-3">
        <div>
          <h1 className="text-xl font-semibold">Riwayat absen</h1>
          <p className="text-sm font-medium">Periode {formatDateRange(from, to)}</p>
          <p className="text-sm text-muted-foreground">
            {totals.days} hari hadir · total kerja {formatMinutes(totals.minutes)} dari minimum {formatMinutes(totals.minMinutes)}
          </p>
          <p className="text-sm text-muted-foreground">
            Lebih {formatMinutes(totals.extraMinutes)} · kurang {formatMinutes(totals.shortMinutes)} · telat {totals.lateDays} hari ({formatMinutes(totals.lateMinutes)})
          </p>
          <p className="text-xs text-muted-foreground">Minimal kerja {formatMinutes(minMinutes)} per hari. Hari yang belum absen pulang belum dihitung.</p>
        </div>
        <div className="flex flex-col gap-1.5">
          <Label htmlFor="history-month">Periode</Label>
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
        <EmptyState icon={CalendarClockIcon} title="Belum ada absen di periode ini" description="Absen masuk dan pulang akan tercatat di sini." />
      ) : (
        <ul className="flex flex-col gap-2">
          {rows.map((r, i) => (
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
              {/* Dihitung per hari: cukup sekali di sesi teratas tanggal itu. */}
              {rows[i - 1]?.businessDate !== r.businessDate && workDayNote(r.day) ? <p className="font-medium">{workDayNote(r.day)}</p> : null}
            </li>
          ))}
        </ul>
      )}
    </StaffShell>
  );
}

type Kind = "missing_attendance" | "missing_check_in" | "missing_check_out" | "extra_hours";

/**
 * Pengajuan absen: absen masuk dan absen pulang dipilih terpisah (satu atau keduanya, 3 Desember 2026),
 * atau tambahan jam kerja (masih bekerja setelah absen pulang). Berlaku setelah disetujui Manager/Owner.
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
  // Dari halaman Absen: ?extra = tambahan jam kerja, ?ajukan = langsung buka form pengajuan.
  const params = typeof window !== "undefined" ? new URLSearchParams(window.location.search) : null;
  const wantsExtra = !!params?.has("extra") && closedSessions.length > 0;
  const [open, setOpen] = useState(wantsExtra || !!params?.has("ajukan"));
  const [extra, setExtra] = useState(wantsExtra);
  const [checkInPicked, setCheckInPicked] = useState(openSessions.length === 0);
  const [checkOutPicked, setCheckOutPicked] = useState(openSessions.length > 0);
  const kind: Kind | null = extra
    ? "extra_hours"
    : checkInPicked && checkOutPicked
      ? "missing_attendance"
      : checkInPicked
        ? "missing_check_in"
        : checkOutPicked
          ? "missing_check_out"
          : null;
  const pickSession = kind === "extra_hours" || kind === "missing_check_out";
  const sessions = kind === "extra_hours" ? closedSessions : openSessions;
  const [attendanceId, setAttendanceId] = useState((wantsExtra ? closedSessions : openSessions)[0]?.id ?? "");
  const [checkIn, setCheckIn] = useState("");
  const [checkOut, setCheckOut] = useState("");
  const [reason, setReason] = useState("");
  const [pending, setPending] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const needsIn = kind === "missing_attendance" || kind === "missing_check_in";
  const needsOut = kind !== null && kind !== "missing_check_in";
  const valid =
    kind !== null &&
    reason.trim().length >= 3 &&
    (!needsIn || checkIn !== "") &&
    (!needsOut || checkOut !== "") &&
    (!pickSession || sessions.some((s) => s.id === attendanceId));
  const chooseExtra = (next: boolean) => {
    setExtra(next);
    setAttendanceId((next ? closedSessions : openSessions)[0]?.id ?? "");
  };

  function submit(e: React.FormEvent) {
    e.preventDefault();
    if (!kind) return;
    setError(null);
    router.post(
      "/staff/attendance/corrections",
      { kind, attendanceId: pickSession ? attendanceId : null, checkIn: needsIn ? checkIn : null, checkOut: needsOut ? checkOut : null, reason },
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

  const toggle = (pressed: boolean) =>
    cn(
      "flex min-h-14 flex-col items-center justify-center gap-0.5 rounded-xl border px-3 py-2 text-sm font-medium transition-colors focus-visible:ring-3 focus-visible:ring-ring/50 focus-visible:outline-none",
      pressed ? "border-brand bg-brand/10 text-foreground" : "bg-card text-muted-foreground hover:border-brand",
    );

  return (
    <>
      <Button variant="outline" size="lg" className="w-full" onClick={() => setOpen(true)}>
        <ClipboardPenIcon aria-hidden /> Ajukan absen
      </Button>
      <Dialog open={open} onOpenChange={setOpen}>
        <DialogContent className="sm:max-w-md">
          <DialogHeader>
            <DialogTitle>Ajukan absen</DialogTitle>
            <DialogDescription>Lupa absen masuk, lupa absen pulang, atau keduanya. Alasan wajib diisi. Berlaku setelah disetujui Manager atau Owner.</DialogDescription>
          </DialogHeader>
          <form id="correction-form" className="flex flex-col gap-4" onSubmit={submit}>
            {extra ? (
              <p className="rounded-lg bg-muted p-3 text-sm">
                Tambahan jam kerja: masih bekerja setelah absen pulang.{" "}
                <button type="button" className="font-medium text-brand-strong underline underline-offset-2" onClick={() => chooseExtra(false)}>
                  Ganti ke pengajuan absen
                </button>
              </p>
            ) : (
              <fieldset className="flex flex-col gap-1.5">
                <legend className="mb-1.5 text-sm font-medium">Yang diajukan (pilih satu atau keduanya)</legend>
                <div className="grid grid-cols-2 gap-2">
                  <button type="button" aria-pressed={checkInPicked} className={toggle(checkInPicked)} onClick={() => setCheckInPicked((v) => !v)}>
                    <LogInIcon className="size-5" aria-hidden />
                    Absen masuk
                  </button>
                  <button type="button" aria-pressed={checkOutPicked} className={toggle(checkOutPicked)} onClick={() => setCheckOutPicked((v) => !v)}>
                    <LogOutIcon className="size-5" aria-hidden />
                    Absen pulang
                  </button>
                </div>
                {kind === null ? <p className="text-xs text-muted-foreground">Pilih absen masuk, absen pulang, atau keduanya.</p> : null}
                {kind === "missing_check_in" ? (
                  <p className="text-xs text-muted-foreground">Setelah disetujui, absen pulang seperti biasa dari halaman Absen. Untuk hari yang sudah lewat, pilih keduanya.</p>
                ) : null}
                {kind === "missing_check_out" && openSessions.length === 0 ? (
                  <p className="text-xs text-warning-strong">Tidak ada sesi yang belum absen pulang. Kalau lupa absen masuk juga, pilih keduanya.</p>
                ) : null}
                {closedSessions.length > 0 ? (
                  <button type="button" className="w-fit text-xs font-medium text-brand-strong underline underline-offset-2" onClick={() => chooseExtra(true)}>
                    Masih bekerja setelah absen pulang? Ajukan tambahan jam kerja
                  </button>
                ) : null}
              </fieldset>
            )}
            {pickSession && sessions.length > 0 ? (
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
            ) : null}
            {needsIn || needsOut ? (
              <div className="grid gap-4 sm:grid-cols-2">
                {needsIn ? (
                  <div className="flex flex-col gap-1.5">
                    <Label htmlFor="correction-in">Jam masuk</Label>
                    <Input id="correction-in" type="datetime-local" value={checkIn} onChange={(e) => setCheckIn(e.target.value)} required />
                  </div>
                ) : null}
                {needsOut ? (
                  <div className="flex flex-col gap-1.5">
                    <Label htmlFor="correction-out">{kind === "extra_hours" ? "Jam selesai bekerja" : "Jam pulang"}</Label>
                    <Input id="correction-out" type="datetime-local" value={checkOut} onChange={(e) => setCheckOut(e.target.value)} required />
                  </div>
                ) : null}
              </div>
            ) : null}
            <div className="flex flex-col gap-1.5">
              <Label htmlFor="correction-reason">Alasan</Label>
              <Textarea id="correction-reason" value={reason} maxLength={300} onChange={(e) => setReason(e.target.value)} placeholder="Mis. lupa absen masuk karena langsung ke supplier" />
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
              Kirim pengajuan
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </>
  );
}

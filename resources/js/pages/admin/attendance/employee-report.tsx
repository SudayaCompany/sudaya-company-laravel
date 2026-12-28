import { Head, Link, router } from "@inertiajs/react";
import { ArrowLeftIcon } from "lucide-react";

import { PageHeader } from "@/components/page-header";
import { Badge } from "@/components/ui/badge";
import { buttonVariants } from "@/components/ui/button";
import { Card, CardContent } from "@/components/ui/card";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/components/ui/table";
import { AdminLayout } from "@/layouts/admin-layout";
import { formatDateRange, formatMinutes, type WorkDay } from "@/lib/attendance";
import type { ReportRow } from "@/pages/admin/attendance/reports";

type Session = { id: string; checkInAt: string; checkOutAt: string | null; manual: boolean; outside: boolean };
type Props = {
  outlet: { id: string; name: string; timezone: string };
  report: { from: string; to: string; period: string; employee: ReportRow; days: { date: string; day: WorkDay | null; sessions: Session[] }[] };
};

export default function EmployeeAttendanceReport({ outlet, report }: Props) {
  const { employee, days } = report;
  const time = new Intl.DateTimeFormat("id-ID", { hour: "2-digit", minute: "2-digit", timeZone: outlet.timezone });
  const date = new Intl.DateTimeFormat("id-ID", { weekday: "long", day: "numeric", month: "short", year: "numeric", timeZone: "UTC" });
  const go = (params: Record<string, string>) =>
    router.get(`/admin/attendance/reports/${employee.id}`, { outlet: outlet.id, from: report.from, to: report.to, ...params }, { preserveScroll: true, replace: true });
  const minutes = (value: number) => (value > 0 ? formatMinutes(value) : "—");

  return (
    <AdminLayout>
      <Head title={`Absen ${employee.fullName}`} />
      <PageHeader
        title={employee.fullName}
        description={`${employee.code}${employee.position ? ` · ${employee.position}` : ""} · ${outlet.name} · ${formatDateRange(report.from, report.to)}`}
      >
        <Link href={`/admin/attendance/reports?outlet=${outlet.id}&from=${report.from}&to=${report.to}`} className={buttonVariants({ variant: "outline" })}>
          <ArrowLeftIcon aria-hidden /> Rekap absensi
        </Link>
      </PageHeader>

      <div className="flex flex-wrap items-end gap-3">
        <div className="flex flex-col gap-1.5">
          <Label htmlFor="detail-period">Periode cut off</Label>
          <Input id="detail-period" type="month" value={report.period} className="w-44" onChange={(e) => e.target.value && go({ period: e.target.value })} />
        </div>
        <div className="flex flex-col gap-1.5">
          <Label htmlFor="detail-from">Dari</Label>
          <Input id="detail-from" type="date" value={report.from} className="w-44" onChange={(e) => e.target.value && go({ from: e.target.value })} />
        </div>
        <div className="flex flex-col gap-1.5">
          <Label htmlFor="detail-to">Sampai</Label>
          <Input id="detail-to" type="date" value={report.to} className="w-44" onChange={(e) => e.target.value && go({ to: e.target.value })} />
        </div>
      </div>

      <p className="text-sm">
        <span className="font-medium">{employee.days} hari hadir</span> · total kerja {formatMinutes(employee.minutes)} dari minimum {formatMinutes(employee.minMinutes)} · lebih{" "}
        {formatMinutes(employee.extraMinutes)} · kurang {formatMinutes(employee.shortMinutes)} · telat {employee.lateDays} hari ({formatMinutes(employee.lateMinutes)})
      </p>

      <Card>
        <CardContent className="overflow-x-auto">
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>Tanggal</TableHead>
                <TableHead>Masuk – pulang</TableHead>
                <TableHead className="text-right">Total kerja</TableHead>
                <TableHead className="text-right">Telat</TableHead>
                <TableHead className="text-right">Kurang</TableHead>
                <TableHead className="text-right">Lebih</TableHead>
                <TableHead>Keterangan</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              {days.map(({ date: iso, day, sessions }) => (
                <TableRow key={iso} className={day ? undefined : "text-muted-foreground"}>
                  <TableCell className="font-medium">{date.format(new Date(`${iso}T00:00:00Z`))}</TableCell>
                  <TableCell className="tabular-nums">
                    {day
                      ? sessions.map((s) => (
                          <span key={s.id} className="block">
                            {time.format(new Date(s.checkInAt))} – {s.checkOutAt ? time.format(new Date(s.checkOutAt)) : "…"}
                          </span>
                        ))
                      : "—"}
                  </TableCell>
                  <TableCell className="text-right tabular-nums">{day ? minutes(day.minutes) : "—"}</TableCell>
                  <TableCell className="text-right tabular-nums">{day ? minutes(day.lateMinutes) : "—"}</TableCell>
                  <TableCell className="text-right tabular-nums">{day ? minutes(day.shortMinutes) : "—"}</TableCell>
                  <TableCell className="text-right tabular-nums">{day ? minutes(day.extraMinutes) : "—"}</TableCell>
                  <TableCell>
                    <span className="flex flex-wrap gap-1.5">
                      {day === null ? "Tidak ada absen" : null}
                      {day && !day.complete ? <span className="font-medium text-warning-strong">Belum absen pulang</span> : null}
                      {sessions.some((s) => s.manual) ? <Badge variant="secondary">Koreksi</Badge> : null}
                      {sessions.some((s) => s.outside) ? <Badge variant="outline">Tugas luar</Badge> : null}
                    </span>
                  </TableCell>
                </TableRow>
              ))}
            </TableBody>
          </Table>
        </CardContent>
      </Card>
      <p className="text-xs text-muted-foreground">
        &quot;Tidak ada absen&quot; bisa berarti libur, izin, atau tidak masuk; jadwal libur belum dicatat di sistem. Tanggal yang belum tiba tidak ditampilkan.
      </p>
    </AdminLayout>
  );
}

import { Head, router } from "@inertiajs/react";
import { useState } from "react";

import { Field, FormActions, FormError, FormSection, ToggleRow } from "@/components/form-layout";
import { PageHeader } from "@/components/page-header";
import { Input } from "@/components/ui/input";
import { NativeSelect, NativeSelectOption } from "@/components/ui/native-select";
import { AdminLayout } from "@/layouts/admin-layout";
import { useInlineFlashError } from "@/lib/feedback";

type Employee = {
  id: string;
  code: string;
  fullName: string;
  phone: string | null;
  position: string | null;
  outletId: string;
  joinedAt: string | null;
  userId: string | null;
  isActive: boolean;
};
type Props = {
  employee: Employee | null;
  outlets: { id: string; name: string }[];
  accounts: { id: string; fullName: string; email: string | null }[];
  /** Hanya ada di form karyawan baru, dan hanya bila boleh mengelola akun staf. */
  roles?: { id: string; name: string }[];
};

export default function EmployeeForm({ employee, outlets, accounts, roles = [] }: Props) {
  useInlineFlashError();
  const editing = employee !== null;
  const [values, setValues] = useState({
    employeeCode: employee?.code ?? "",
    fullName: employee?.fullName ?? "",
    phone: employee?.phone ?? "",
    position: employee?.position ?? "",
    outletId: employee?.outletId ?? outlets[0]?.id ?? "",
    joinedAt: employee?.joinedAt ?? "",
    userId: employee?.userId ?? "",
    isActive: employee?.isActive ?? true,
    // Karyawan baru langsung dibuatkan akun login (bila boleh), jadi tidak perlu ke menu Staf dulu.
    createAccount: !editing && roles.length > 0,
    email: "",
    roleId: "",
  });
  const [pending, setPending] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const set = (key: keyof typeof values) => (e: React.ChangeEvent<HTMLInputElement | HTMLSelectElement>) => setValues((v) => ({ ...v, [key]: e.target.value }));

  function submit(e: React.FormEvent) {
    e.preventDefault();
    setError(null);
    const url = editing ? `/admin/employees/${employee.id}` : "/admin/employees";
    const options = {
      preserveScroll: true,
      onStart: () => setPending(true),
      onFinish: () => setPending(false),
      onFlash: (flash: Record<string, unknown>) => {
        if (typeof flash.error === "string") setError(flash.error);
      },
    };
    if (editing) router.put(url, values, options);
    else router.post(url, values, options);
  }

  return (
    <AdminLayout breadcrumbs={[{ label: "Karyawan", href: "/admin/employees" }, { label: editing ? employee.fullName : "Karyawan baru" }]}>
      <Head title={editing ? `Ubah ${employee.fullName}` : "Karyawan baru"} />
      <PageHeader title={editing ? employee.fullName : "Karyawan baru"} description={editing ? `Kode ${employee.code}` : undefined} />
      <form className="flex max-w-2xl flex-col gap-6" onSubmit={submit}>
        <FormSection title="Data karyawan">
          <div className="grid gap-4 sm:grid-cols-2">
            <Field label="Nama lengkap" htmlFor="employee-name">
              <Input id="employee-name" value={values.fullName} onChange={set("fullName")} required maxLength={80} />
            </Field>
            <Field label="Jabatan" htmlFor="employee-position" optional>
              <Input id="employee-position" value={values.position} onChange={set("position")} maxLength={60} placeholder="Barista, Kasir" />
            </Field>
            <Field label="Outlet" htmlFor="employee-outlet">
              <NativeSelect id="employee-outlet" className="w-full" value={values.outletId} onChange={set("outletId")} required>
                {outlets.map((o) => (
                  <NativeSelectOption key={o.id} value={o.id}>
                    {o.name}
                  </NativeSelectOption>
                ))}
              </NativeSelect>
            </Field>
            <Field label="No. HP" htmlFor="employee-phone" optional>
              <Input id="employee-phone" type="tel" inputMode="tel" value={values.phone} onChange={set("phone")} maxLength={20} />
            </Field>
            <Field label="Tanggal bergabung" htmlFor="employee-joined" optional>
              <Input id="employee-joined" type="date" value={values.joinedAt} onChange={set("joinedAt")} />
            </Field>
            <Field label="Kode karyawan" htmlFor="employee-code" optional={!editing}>
              <Input
                id="employee-code"
                value={values.employeeCode}
                onChange={set("employeeCode")}
                required={editing}
                maxLength={20}
                autoCapitalize="characters"
                placeholder={editing ? undefined : "Otomatis, mis. K-001"}
              />
            </Field>
          </div>
          {editing ? (
            <ToggleRow
              label="Karyawan aktif"
              description={values.isActive ? undefined : "Tidak bisa absen dan tidak muncul di papan kehadiran."}
              checked={values.isActive}
              onChange={(checked) => setValues((v) => ({ ...v, isActive: checked }))}
            />
          ) : null}
        </FormSection>

        <FormSection title="Akun untuk absen dari HP">
          {!editing && roles.length > 0 ? (
            <ToggleRow label="Buatkan akun login baru" checked={values.createAccount} onChange={(checked) => setValues((v) => ({ ...v, createAccount: checked }))} />
          ) : null}
          {values.createAccount ? (
            <div className="grid gap-4 sm:grid-cols-2">
              <Field label="Email login" htmlFor="employee-email" hint="Link undangan muncul setelah disimpan.">
                <Input id="employee-email" type="email" autoComplete="off" value={values.email} onChange={set("email")} required maxLength={254} />
              </Field>
              <Field label="Peran" htmlFor="employee-role">
                <NativeSelect id="employee-role" className="w-full" value={values.roleId} onChange={set("roleId")} required>
                  <NativeSelectOption value="" disabled>
                    Pilih peran
                  </NativeSelectOption>
                  {roles.map((r) => (
                    <NativeSelectOption key={r.id} value={r.id}>
                      {r.name}
                    </NativeSelectOption>
                  ))}
                </NativeSelect>
              </Field>
            </div>
          ) : (
            <Field label="Akun yang sudah ada" htmlFor="employee-account" optional hint={accounts.length === 0 ? "Belum ada akun bebas. Buat akun di menu Staf." : undefined}>
              <NativeSelect id="employee-account" className="w-full" value={values.userId} onChange={set("userId")}>
                <NativeSelectOption value="">Belum ditautkan</NativeSelectOption>
                {accounts.map((a) => (
                  <NativeSelectOption key={a.id} value={a.id}>
                    {a.fullName}
                    {a.email ? ` · ${a.email}` : ""}
                  </NativeSelectOption>
                ))}
              </NativeSelect>
            </Field>
          )}
        </FormSection>

        <FormError message={error} />
        <FormActions submitLabel={editing ? "Simpan" : "Tambah karyawan"} pending={pending} cancelHref="/admin/employees" />
      </form>
    </AdminLayout>
  );
}

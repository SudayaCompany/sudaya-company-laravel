import { Head, router, usePage } from "@inertiajs/react";
import { KeyRoundIcon, Loader2Icon, PencilIcon, PlusIcon, SearchIcon, Trash2Icon, UserPlusIcon, XIcon } from "lucide-react";
import { useState } from "react";

import { ConfirmAction } from "@/components/confirm-action";
import { OneTimeLink } from "@/components/one-time-link";
import { PageHeader } from "@/components/page-header";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/components/ui/card";
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { NativeSelect, NativeSelectOption } from "@/components/ui/native-select";
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/components/ui/table";
import { usePost } from "@/hooks/use-post";
import { AdminLayout } from "@/layouts/admin-layout";
import { scopeLabel } from "@/lib/format";
import type { Option, SharedProps } from "@/types";

type Grant = { userRoleId: string; roleId: string; roleName: string; outletId: string | null };
type UserRow = { id: string; fullName: string; email: string | null; isActive: boolean; deletable: boolean; grants: Grant[] };
type Props = {
  users: UserRow[];
  roles: { id: string; name: string }[];
  outlets: { id: string; name: string }[];
};

const ALL_OUTLETS = "";

export default function Users({ users, roles, outlets }: Props) {
  const { auth } = usePage<SharedProps>().props;
  const actorId = auth!.user.id;
  const roleOptions = roles.map((r) => ({ id: r.id, label: r.name }));
  const outletOptions = outlets.map((o) => ({ id: o.id, label: o.name }));
  const outletNames = new Map(outlets.map((o) => [o.id, o.name]));
  const [link, setLink] = useState<{ title: string; url: string } | null>(null);
  const [search, setSearch] = useState("");
  const term = search.trim().toLowerCase();
  const shown = term === "" ? users : users.filter((u) => u.fullName.toLowerCase().includes(term) || (u.email ?? "").toLowerCase().includes(term));

  return (
    <AdminLayout>
      <Head title="Staf" />
      <PageHeader
        title="Staf"
        description={`Akun staf ${auth!.user.company}. Setiap perubahan akses tercatat di log aktivitas.`}
      />

      <Card>
        <CardHeader>
          <CardTitle>Undang staf</CardTitle>
          <CardDescription>
            Staf membuat password sendiri lewat link undangan. Anda hanya bisa memberi peran yang
            izinnya juga Anda miliki.
          </CardDescription>
        </CardHeader>
        <CardContent>
          <InviteStaffForm
            roles={roleOptions}
            outlets={outletOptions}
            onLink={(url) => setLink(url ? { title: "Link undangan", url } : null)}
          />
        </CardContent>
      </Card>

      {link ? <OneTimeLink title={link.title} url={link.url} /> : null}

      <Card>
        <CardHeader>
          <CardTitle>Daftar akun</CardTitle>
          <CardDescription>{term === "" ? `${users.length} akun terdaftar` : `${shown.length} dari ${users.length} akun`}</CardDescription>
        </CardHeader>
        <CardContent className="flex flex-col gap-3 overflow-x-auto">
          <div className="relative max-w-sm">
            <SearchIcon className="pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2 text-muted-foreground" aria-hidden />
            <Input type="search" value={search} onChange={(e) => setSearch(e.target.value)} placeholder="Cari nama atau email" aria-label="Cari staf" className="pl-8" />
          </div>
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>Nama</TableHead>
                <TableHead>Peran</TableHead>
                <TableHead>Status</TableHead>
                <TableHead className="text-right">Aksi</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              {shown.map((user) => {
                const isSelf = user.id === actorId;
                return (
                  <TableRow key={user.id} className="align-top">
                    <TableCell>
                      <p className="font-medium">{user.fullName}</p>
                      <p className="text-xs text-muted-foreground">{user.email ?? "—"}</p>
                    </TableCell>
                    <TableCell>
                      <div className="flex flex-col gap-2">
                        <div className="flex flex-wrap gap-1.5">
                          {user.grants.length === 0 ? (
                            <span className="text-xs text-muted-foreground">Belum ada role</span>
                          ) : (
                            user.grants.map((grant) => (
                              <Badge key={grant.userRoleId} variant="secondary" className="gap-1">
                                {grant.roleName} · {scopeLabel(grant.outletId, outletNames)}
                                {isSelf ? null : (
                                  <RevokeRoleButton userRoleId={grant.userRoleId} label={grant.roleName} userName={user.fullName} />
                                )}
                              </Badge>
                            ))
                          )}
                        </div>
                        {isSelf ? null : (
                          <RoleAssigner userId={user.id} roles={roleOptions} outlets={outletOptions} />
                        )}
                      </div>
                    </TableCell>
                    <TableCell>
                      <Badge variant={user.isActive ? "default" : "destructive"}>
                        {user.isActive ? "Aktif" : "Nonaktif"}
                      </Badge>
                    </TableCell>
                    <TableCell className="text-right">
                      {isSelf ? (
                        <span className="text-xs text-muted-foreground">Akun Anda</span>
                      ) : (
                        <div className="flex flex-wrap justify-end gap-2">
                          <EditUser user={user} />
                          {user.isActive ? (
                            <RecoveryButton
                              userId={user.id}
                              userName={user.fullName}
                              onLink={(url) => setLink({ title: `Link reset password ${user.fullName}`, url })}
                            />
                          ) : null}
                          <StatusToggle userId={user.id} userName={user.fullName} isActive={user.isActive} />
                          {user.deletable ? <DeleteUser userId={user.id} userName={user.fullName} /> : null}
                        </div>
                      )}
                    </TableCell>
                  </TableRow>
                );
              })}
            </TableBody>
          </Table>
        </CardContent>
      </Card>
    </AdminLayout>
  );
}

function InviteStaffForm({
  roles,
  outlets,
  onLink,
}: {
  roles: Option[];
  outlets: Option[];
  onLink: (url: string | null) => void;
}) {
  const { pending, post } = usePost();

  function onSubmit(event: React.FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = event.currentTarget;
    const data = new FormData(form);
    const outletId = String(data.get("outletId") ?? "");
    onLink(null);
    post(
      "/admin/users/invite",
      {
        email: String(data.get("email") ?? ""),
        fullName: String(data.get("fullName") ?? ""),
        roleId: String(data.get("roleId") ?? ""),
        outletId: outletId === "" ? null : outletId,
      },
      (flash) => {
        if (flash.success) form.reset();
        if (flash.link) onLink(flash.link);
      },
    );
  }

  return (
    <form
      onSubmit={onSubmit}
      className="grid gap-3 sm:grid-cols-2 lg:grid-cols-[1fr_1fr_auto_auto_auto] lg:items-end"
    >
      <div className="flex flex-col gap-1.5">
        <Label htmlFor="invite-name">Nama lengkap</Label>
        <Input id="invite-name" name="fullName" required minLength={2} />
      </div>
      <div className="flex flex-col gap-1.5">
        <Label htmlFor="invite-email">Email</Label>
        <Input id="invite-email" name="email" type="email" required />
      </div>
      <div className="flex flex-col gap-1.5">
        <Label htmlFor="invite-role">Peran</Label>
        {/* Tanpa pilihan bawaan: peran wajib dipilih sadar (bawaan lama = Super Admin, berisiko). */}
        <NativeSelect id="invite-role" name="roleId" required defaultValue="" className="w-full">
          <NativeSelectOption value="" disabled>
            Pilih peran
          </NativeSelectOption>
          {roles.map((role) => (
            <NativeSelectOption key={role.id} value={role.id}>
              {role.label}
            </NativeSelectOption>
          ))}
        </NativeSelect>
      </div>
      <div className="flex flex-col gap-1.5">
        <Label htmlFor="invite-outlet">Outlet</Label>
        <NativeSelect id="invite-outlet" name="outletId" className="w-full">
          <NativeSelectOption value="">Semua outlet</NativeSelectOption>
          {outlets.map((outlet) => (
            <NativeSelectOption key={outlet.id} value={outlet.id}>
              {outlet.label}
            </NativeSelectOption>
          ))}
        </NativeSelect>
      </div>
      <Button type="submit" disabled={pending}>
        {pending ? <Loader2Icon className="animate-spin" /> : <UserPlusIcon />}
        Undang
      </Button>
    </form>
  );
}

function RoleAssigner({ userId, roles, outlets }: { userId: string; roles: Option[]; outlets: Option[] }) {
  // Tanpa pilihan bawaan agar tidak tak sengaja memberi peran pertama (Super Admin).
  const [roleId, setRoleId] = useState("");
  const [outletId, setOutletId] = useState(ALL_OUTLETS);
  const { pending, post } = usePost();

  return (
    <div className="flex flex-wrap items-center gap-2">
      <NativeSelect size="sm" aria-label="Role" value={roleId} onChange={(e) => setRoleId(e.target.value)}>
        <NativeSelectOption value="" disabled>
          Pilih peran
        </NativeSelectOption>
        {roles.map((role) => (
          <NativeSelectOption key={role.id} value={role.id}>
            {role.label}
          </NativeSelectOption>
        ))}
      </NativeSelect>
      <NativeSelect size="sm" aria-label="Scope outlet" value={outletId} onChange={(e) => setOutletId(e.target.value)}>
        <NativeSelectOption value={ALL_OUTLETS}>Semua outlet</NativeSelectOption>
        {outlets.map((outlet) => (
          <NativeSelectOption key={outlet.id} value={outlet.id}>
            {outlet.label}
          </NativeSelectOption>
        ))}
      </NativeSelect>
      <Button
        size="sm"
        variant="outline"
        disabled={pending || !roleId}
        onClick={() =>
          post("/admin/users/assign-role", {
            userId,
            roleId,
            outletId: outletId === ALL_OUTLETS ? null : outletId,
          })
        }
      >
        {pending ? <Loader2Icon className="animate-spin" /> : <PlusIcon />}
        Tambah peran
      </Button>
    </div>
  );
}

function RevokeRoleButton({ userRoleId, label, userName }: { userRoleId: string; label: string; userName: string }) {
  const { pending, post } = usePost();
  return (
    <ConfirmAction
      trigger={
        <button
          type="button"
          disabled={pending}
          className="relative -my-1 -mr-1 rounded-full p-1 text-muted-foreground after:absolute after:-inset-2 hover:bg-destructive/10 hover:text-destructive-strong disabled:opacity-50"
          aria-label={`Cabut peran ${label}`}
        >
          {pending ? <Loader2Icon className="size-3.5 animate-spin" /> : <XIcon className="size-3.5" />}
        </button>
      }
      title="Cabut peran?"
      description={`${userName} tidak lagi memiliki akses ${label}. Perubahan tercatat di log aktivitas.`}
      confirmLabel="Cabut peran"
      onConfirm={() => post("/admin/users/revoke-role", { userRoleId })}
    />
  );
}

function StatusToggle({ userId, userName, isActive }: { userId: string; userName: string; isActive: boolean }) {
  const { pending, post } = usePost();
  const toggle = () => post("/admin/users/set-active", { userId, isActive: !isActive });
  // Menonaktifkan langsung memutus akses staf (bisa terjadi saat jam buka), jadi wajib dikonfirmasi.
  return isActive ? (
    <ConfirmAction
      trigger={
        <Button size="sm" variant="destructive" disabled={pending}>
          {pending ? <Loader2Icon className="animate-spin" /> : null}
          Nonaktifkan
        </Button>
      }
      title="Nonaktifkan akun?"
      description={`${userName} langsung keluar dari semua perangkat dan tidak bisa masuk sampai diaktifkan lagi.`}
      confirmLabel="Nonaktifkan akun"
      onConfirm={toggle}
    />
  ) : (
    <Button size="sm" variant="outline" disabled={pending} onClick={toggle}>
      {pending ? <Loader2Icon className="animate-spin" /> : null}
      Aktifkan
    </Button>
  );
}

/** Hanya untuk akun yang belum pernah dipakai; akun lain cukup dinonaktifkan agar riwayatnya utuh. */
function EditUser({ user }: { user: UserRow }) {
  const [open, setOpen] = useState(false);
  const [values, setValues] = useState({ fullName: user.fullName, email: user.email ?? "" });
  const [pending, setPending] = useState(false);

  function submit(e: React.FormEvent) {
    e.preventDefault();
    router.post(
      "/admin/users/update",
      { userId: user.id, ...values },
      {
        preserveScroll: true,
        onStart: () => setPending(true),
        onFinish: () => setPending(false),
        // Pesan gagal tampil sebagai toast; dialog tetap terbuka supaya bisa dikoreksi.
        onFlash: (flash) => {
          if (!(flash as { error?: unknown }).error) setOpen(false);
        },
      },
    );
  }

  return (
    <>
      <Button
        size="sm"
        variant="outline"
        onClick={() => {
          setValues({ fullName: user.fullName, email: user.email ?? "" });
          setOpen(true);
        }}
      >
        <PencilIcon /> Ubah
      </Button>
      <Dialog open={open} onOpenChange={setOpen}>
        <DialogContent className="sm:max-w-md">
          <DialogHeader>
            <DialogTitle>Ubah akun</DialogTitle>
            <DialogDescription>Email ini dipakai untuk login. Password tidak berubah.</DialogDescription>
          </DialogHeader>
          <form className="flex flex-col gap-4" onSubmit={submit}>
            <div className="flex flex-col gap-1.5">
              <Label htmlFor={`edit-name-${user.id}`}>Nama</Label>
              <Input id={`edit-name-${user.id}`} value={values.fullName} onChange={(e) => setValues((v) => ({ ...v, fullName: e.target.value }))} required minLength={2} maxLength={100} />
            </div>
            <div className="flex flex-col gap-1.5">
              <Label htmlFor={`edit-email-${user.id}`}>Email login</Label>
              <Input id={`edit-email-${user.id}`} type="email" value={values.email} onChange={(e) => setValues((v) => ({ ...v, email: e.target.value }))} required maxLength={254} />
            </div>
            <DialogFooter>
              <Button type="button" variant="outline" onClick={() => setOpen(false)}>
                Batal
              </Button>
              <Button type="submit" disabled={pending}>
                {pending ? <Loader2Icon className="animate-spin" /> : null}
                Simpan
              </Button>
            </DialogFooter>
          </form>
        </DialogContent>
      </Dialog>
    </>
  );
}

function DeleteUser({ userId, userName }: { userId: string; userName: string }) {
  const { pending, post } = usePost();
  return (
    <ConfirmAction
      trigger={
        <Button size="sm" variant="ghost" className="text-destructive-strong" disabled={pending}>
          {pending ? <Loader2Icon className="animate-spin" /> : <Trash2Icon />}
          Hapus
        </Button>
      }
      title="Hapus akun?"
      description={`Akun ${userName} belum pernah dipakai, jadi bisa dihapus permanen. Link undangan yang sudah dikirim ikut tidak berlaku.`}
      confirmLabel="Hapus akun"
      onConfirm={() => post("/admin/users/delete", { userId })}
    />
  );
}

function RecoveryButton({ userId, userName, onLink }: { userId: string; userName: string; onLink: (url: string) => void }) {
  const { pending, post } = usePost();
  return (
    <ConfirmAction
      trigger={
        <Button size="sm" variant="outline" disabled={pending}>
          {pending ? <Loader2Icon className="animate-spin" /> : <KeyRoundIcon />}
          Reset password
        </Button>
      }
      title="Buat link reset password?"
      description={`Link sekali pakai untuk ${userName} akan ditampilkan satu kali. Kirimkan hanya kepada yang bersangkutan.`}
      confirmLabel="Buat link reset"
      destructive={false}
      onConfirm={() => post("/admin/users/recovery", { userId }, (flash) => flash.link && onLink(flash.link))}
    />
  );
}

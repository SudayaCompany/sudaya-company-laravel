import { Head, router } from "@inertiajs/react";
import { ArrowUpRightIcon, ImagePlusIcon, Loader2Icon, PlusIcon, Trash2Icon } from "lucide-react";
import { useRef, useState } from "react";

import { Field, FormActions, ToggleRow } from "@/components/form-layout";
import { PageHeader } from "@/components/page-header";
import { Button, buttonVariants } from "@/components/ui/button";
import {
    Card,
    CardAction,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from "@/components/ui/card";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Textarea } from "@/components/ui/textarea";
import { AdminLayout } from "@/layouts/admin-layout";

type Program = {
    title: string;
    body: string;
    url: string | null;
    active: boolean;
};
type Training = {
    title: string;
    schedule: string | null;
    location: string | null;
    description: string | null;
    url: string | null;
    image: string | null;
    imageUrl: string | null;
    active: boolean;
};
type Content = {
    about: string;
    programs: Program[];
    donationUrl: string | null;
    whatsapp: string | null;
    instagram: string | null;
    youtube: string | null;
    shopee: string | null;
    tiktok: string | null;
    email: string | null;
    trainings: Training[];
};

const MAX_TRAININGS = 12;
const MAX_PROGRAMS = 8;
const EMPTY_PROGRAM: Program = { title: "", body: "", url: "", active: true };
const EMPTY_TRAINING: Training = {
    title: "",
    schedule: "",
    location: "",
    description: "",
    url: "",
    image: null,
    imageUrl: null,
    active: true,
};

/** Admin → Konten situs: isi halaman depan publik (tanpa login). */
export default function SiteContentPage({
    brand,
    content,
}: {
    brand: { id: string; name: string };
    content: Content;
}) {
    const [about, setAbout] = useState(content.about);
    const [programs, setPrograms] = useState<Program[]>(content.programs);
    const [donationUrl, setDonationUrl] = useState(content.donationUrl ?? "");
    const [whatsapp, setWhatsapp] = useState(
        content.whatsapp ? `0${content.whatsapp.replace(/^62/, "")}` : "",
    );
    const [instagram, setInstagram] = useState(
        content.instagram ? `@${content.instagram}` : "",
    );
    const [youtube, setYoutube] = useState(
        content.youtube ? `@${content.youtube}` : "",
    );
    const [shopee, setShopee] = useState(content.shopee ?? "");
    const [tiktok, setTiktok] = useState(content.tiktok ?? "");
    const [email, setEmail] = useState(content.email ?? "");
    const [trainings, setTrainings] = useState<Training[]>(content.trainings);
    const [pending, setPending] = useState(false);

    const setProgram = <K extends keyof Program>(
        index: number,
        key: K,
        value: Program[K],
    ) =>
        setPrograms(
            programs.map((p, i) => (i === index ? { ...p, [key]: value } : p)),
        );

    const save = () =>
        router.post(
            "/admin/site",
            {
                about,
                programs,
                donationUrl,
                whatsapp,
                instagram,
                youtube,
                shopee,
                tiktok,
                email,
                trainings: trainings.map(({ imageUrl: _url, ...t }) => t),
            },
            {
                preserveScroll: true,
                onStart: () => setPending(true),
                onFinish: () => setPending(false),
            },
        );

    return (
        <AdminLayout breadcrumbs={[{ label: "Konten situs" }]}>
            <Head title="Konten situs" />
            <PageHeader
                title="Konten situs"
                description={`Isi halaman depan ${brand.name} yang bisa dilihat siapa pun tanpa login.`}
            >
                <a
                    href="/"
                    target="_blank"
                    rel="noopener"
                    className={buttonVariants({ variant: "outline" })}
                >
                    Lihat halaman depan <ArrowUpRightIcon />
                </a>
            </PageHeader>
            <form
                className="flex flex-col gap-6"
                onSubmit={(e) => {
                    e.preventDefault();
                    save();
                }}
            >
                <Card>
                    <CardHeader>
                        <CardTitle>Tentang Sudaya Coffee</CardTitle>
                        <CardDescription>
                            Penjelasan singkat tentang Sudaya. Pisahkan paragraf
                            dengan baris kosong.
                        </CardDescription>
                    </CardHeader>
                    <CardContent>
                        <Label htmlFor="about" className="sr-only">
                            Tentang Sudaya Coffee
                        </Label>
                        <Textarea
                            id="about"
                            value={about}
                            onChange={(e) => setAbout(e.target.value)}
                            maxLength={1200}
                            rows={5}
                            required
                        />
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>Program</CardTitle>
                        <CardDescription>
                            Program yang tampil di halaman depan. Program
                            nonaktif disimpan tapi disembunyikan dari
                            pengunjung.
                        </CardDescription>
                        <CardAction>
                            <Button
                                type="button"
                                variant="outline"
                                disabled={programs.length >= MAX_PROGRAMS}
                                onClick={() =>
                                    setPrograms([
                                        ...programs,
                                        { ...EMPTY_PROGRAM },
                                    ])
                                }
                            >
                                <PlusIcon /> Tambah program
                            </Button>
                        </CardAction>
                    </CardHeader>
                    <CardContent className="grid gap-4 md:grid-cols-2">
                        {programs.length === 0 ? (
                            <p className="text-sm text-muted-foreground">
                                Belum ada program. Bagian Program disembunyikan
                                dari halaman depan.
                            </p>
                        ) : null}
                        {programs.map((program, index) => (
                            <fieldset
                                key={index}
                                className={`flex flex-col gap-3 rounded-xl border p-4 ${program.active ? "" : "bg-muted/50"}`}
                            >
                                <legend className="px-1 text-sm font-medium">
                                    Program {index + 1}
                                    {program.active ? null : (
                                        <span className="ml-2 text-xs font-normal text-muted-foreground">
                                            (nonaktif)
                                        </span>
                                    )}
                                </legend>
                                <div className="flex flex-col gap-1.5">
                                    <Label htmlFor={`program-title-${index}`}>
                                        Judul program {index + 1}
                                    </Label>
                                    <Input
                                        id={`program-title-${index}`}
                                        value={program.title}
                                        onChange={(e) =>
                                            setProgram(
                                                index,
                                                "title",
                                                e.target.value,
                                            )
                                        }
                                        maxLength={60}
                                        required
                                    />
                                </div>
                                <div className="flex flex-col gap-1.5">
                                    <Label htmlFor={`program-body-${index}`}>
                                        Penjelasan
                                    </Label>
                                    <Textarea
                                        id={`program-body-${index}`}
                                        value={program.body}
                                        onChange={(e) =>
                                            setProgram(
                                                index,
                                                "body",
                                                e.target.value,
                                            )
                                        }
                                        maxLength={500}
                                        rows={4}
                                        required
                                    />
                                </div>
                                <div className="flex flex-col gap-1.5">
                                    <Label htmlFor={`program-url-${index}`}>
                                        Tautan berbagi{" "}
                                        <span className="text-xs font-normal text-muted-foreground">
                                            (opsional, https://)
                                        </span>
                                    </Label>
                                    <Input
                                        id={`program-url-${index}`}
                                        type="url"
                                        inputMode="url"
                                        value={program.url ?? ""}
                                        onChange={(e) =>
                                            setProgram(
                                                index,
                                                "url",
                                                e.target.value,
                                            )
                                        }
                                        maxLength={300}
                                        placeholder="https://sahabatberbagi.org/..."
                                    />
                                    <p className="text-xs text-muted-foreground">
                                        Halaman Sahabat Berbagi khusus program
                                        ini. Tampil sebagai tombol "Ikut
                                        berbagi" di kartu program dan di bagian
                                        Sedekah.
                                    </p>
                                </div>
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <label className="flex items-center gap-2 text-sm">
                                        <input
                                            type="checkbox"
                                            className="size-4 accent-primary"
                                            checked={program.active}
                                            onChange={(e) =>
                                                setProgram(
                                                    index,
                                                    "active",
                                                    e.target.checked,
                                                )
                                            }
                                        />
                                        Tampilkan di halaman depan
                                    </label>
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        onClick={() =>
                                            setPrograms(
                                                programs.filter(
                                                    (_, i) => i !== index,
                                                ),
                                            )
                                        }
                                    >
                                        <Trash2Icon /> Hapus
                                    </Button>
                                </div>
                            </fieldset>
                        ))}
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>Info pelatihan</CardTitle>
                        <CardDescription>Pelatihan yang disembunyikan tetap tersimpan di sini.</CardDescription>
                        <CardAction>
                            <Button type="button" variant="outline" disabled={trainings.length >= MAX_TRAININGS} onClick={() => setTrainings([...trainings, { ...EMPTY_TRAINING }])}>
                                <PlusIcon /> Tambah pelatihan
                            </Button>
                        </CardAction>
                    </CardHeader>
                    <CardContent className="flex flex-col gap-4">
                        {trainings.length === 0 ? <p className="text-sm text-muted-foreground">Belum ada pelatihan. Halaman depan menulis “jadwal segera diumumkan”.</p> : null}
                        {trainings.map((training, index) => (
                            <TrainingEditor
                                key={index}
                                index={index}
                                training={training}
                                onChange={(next) => setTrainings(trainings.map((t, i) => (i === index ? next : t)))}
                                onRemove={() => setTrainings(trainings.filter((_, i) => i !== index))}
                            />
                        ))}
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>Sedekah & kontak</CardTitle>
                        <CardDescription>
                            Tautan sedekah membuka situs Sahabat Berbagi. Kontak
                            tampil di footer bila diisi.
                        </CardDescription>
                    </CardHeader>
                    <CardContent className="grid max-w-3xl gap-4 sm:grid-cols-2">
                        <div className="flex flex-col gap-1.5 sm:col-span-2">
                            <Label htmlFor="donation-url">
                                Tautan sedekah umum (Sahabat Berbagi)
                            </Label>
                            <Input
                                id="donation-url"
                                type="url"
                                inputMode="url"
                                value={donationUrl}
                                onChange={(e) => setDonationUrl(e.target.value)}
                                maxLength={300}
                                placeholder="https://sahabatberbagi.org/..."
                            />
                            <p className="text-xs text-muted-foreground">
                                Dipakai bila belum ada program yang punya
                                tautan berbagi sendiri. Kosongkan untuk
                                menyembunyikan ajakan sedekah.
                            </p>
                        </div>
                        <div className="flex flex-col gap-1.5">
                            <Label htmlFor="whatsapp">WhatsApp</Label>
                            <Input
                                id="whatsapp"
                                type="tel"
                                inputMode="tel"
                                value={whatsapp}
                                onChange={(e) => setWhatsapp(e.target.value)}
                                maxLength={30}
                                placeholder="0812 3456 7890"
                            />
                        </div>
                        <div className="flex flex-col gap-1.5">
                            <Label htmlFor="instagram">Instagram</Label>
                            <Input
                                id="instagram"
                                value={instagram}
                                onChange={(e) => setInstagram(e.target.value)}
                                maxLength={120}
                                placeholder="@sudayacoffee"
                            />
                        </div>
                        <div className="flex flex-col gap-1.5">
                            <Label htmlFor="youtube">YouTube</Label>
                            <Input
                                id="youtube"
                                value={youtube}
                                onChange={(e) => setYoutube(e.target.value)}
                                maxLength={120}
                                placeholder="@ZakatSukses"
                            />
                        </div>
                        <div className="flex flex-col gap-1.5">
                            <Label htmlFor="shopee">ShopeeFood</Label>
                            <Input id="shopee" type="url" inputMode="url" value={shopee} onChange={(e) => setShopee(e.target.value)} maxLength={300} placeholder="https://shopee.co.id/..." />
                        </div>
                        <div className="flex flex-col gap-1.5">
                            <Label htmlFor="tiktok">TikTok</Label>
                            <Input id="tiktok" type="url" inputMode="url" value={tiktok} onChange={(e) => setTiktok(e.target.value)} maxLength={300} placeholder="https://vt.tiktok.com/..." />
                        </div>
                        <div className="flex flex-col gap-1.5">
                            <Label htmlFor="email">Email</Label>
                            <Input
                                id="email"
                                type="email"
                                inputMode="email"
                                value={email}
                                onChange={(e) => setEmail(e.target.value)}
                                maxLength={120}
                            />
                        </div>
                    </CardContent>
                </Card>

                <FormActions submitLabel="Simpan konten situs" pending={pending} cancelHref="/admin" />
            </form>
        </AdminLayout>
    );
}

function xsrfToken() {
    const match = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/);
    return match ? decodeURIComponent(match[1]) : "";
}

/** Satu pelatihan: tampil/sembunyi, foto (langsung diunggah, tersimpan saat Simpan), dan isinya. */
function TrainingEditor({ index, training, onChange, onRemove }: { index: number; training: Training; onChange: (next: Training) => void; onRemove: () => void }) {
    const fileInput = useRef<HTMLInputElement>(null);
    const [uploading, setUploading] = useState(false);
    const [photoError, setPhotoError] = useState<string | null>(null);
    const set = (key: "title" | "schedule" | "location" | "description" | "url") => (e: React.ChangeEvent<HTMLInputElement | HTMLTextAreaElement>) => onChange({ ...training, [key]: e.target.value });
    const id = (name: string) => `training-${name}-${index}`;

    async function upload(file: File) {
        setPhotoError(null);
        setUploading(true);
        try {
            const body = new FormData();
            body.append("photo", file);
            const response = await fetch("/admin/site/photo", {
                method: "POST",
                headers: { Accept: "application/json", "X-XSRF-TOKEN": xsrfToken() },
                body,
                credentials: "same-origin",
            });
            const data = (await response.json().catch(() => null)) as { ok: true; path: string; url: string } | { ok: false; error: string } | null;
            if (data?.ok) onChange({ ...training, image: data.path, imageUrl: data.url });
            else setPhotoError(data && !data.ok ? data.error : response.status === 419 ? "Halaman kedaluwarsa. Muat ulang lalu coba lagi." : "Foto gagal diunggah. Coba lagi.");
        } catch {
            setPhotoError("Koneksi terputus. Coba lagi.");
        } finally {
            setUploading(false);
            if (fileInput.current) fileInput.current.value = "";
        }
    }

    return (
        <fieldset className={`grid gap-4 rounded-xl border p-4 sm:grid-cols-[10rem_1fr] ${training.active ? "" : "bg-muted/40"}`}>
            <legend className="px-1 text-sm font-medium">
                {training.title || `Pelatihan ${index + 1}`}
                {training.active ? null : <span className="ml-2 font-normal text-muted-foreground">disembunyikan</span>}
            </legend>

            <div className="flex flex-col gap-2">
                <button
                    type="button"
                    onClick={() => fileInput.current?.click()}
                    disabled={uploading}
                    className="relative flex aspect-[4/3] items-center justify-center overflow-hidden rounded-lg border bg-muted text-muted-foreground transition-colors hover:text-foreground focus-visible:ring-3 focus-visible:ring-ring/50 focus-visible:outline-none"
                    aria-label={training.imageUrl ? "Ganti foto pelatihan" : "Pilih foto pelatihan"}
                >
                    {training.imageUrl ? <img src={training.imageUrl} alt="" className="size-full object-cover" /> : (
                        <span className="flex flex-col items-center gap-1 text-xs">
                            <ImagePlusIcon className="size-6" aria-hidden /> Pilih foto
                        </span>
                    )}
                    {uploading ? (
                        <span className="absolute inset-0 flex items-center justify-center bg-background/70">
                            <Loader2Icon className="size-5 animate-spin" aria-hidden />
                        </span>
                    ) : null}
                </button>
                <input ref={fileInput} type="file" accept="image/jpeg,image/png,image/webp" className="sr-only" tabIndex={-1} onChange={(e) => e.target.files?.[0] && upload(e.target.files[0])} />
                {training.imageUrl ? (
                    <Button type="button" variant="ghost" size="sm" onClick={() => onChange({ ...training, image: null, imageUrl: null })}>
                        Hapus foto
                    </Button>
                ) : null}
                {photoError ? <p role="alert" className="text-xs text-destructive-strong">{photoError}</p> : null}
            </div>

            <div className="grid gap-3 sm:grid-cols-2">
                <Field label="Judul" htmlFor={id("title")} className="sm:col-span-2">
                    <Input id={id("title")} value={training.title} onChange={set("title")} maxLength={100} placeholder="Kelas Dasar Barista" required />
                </Field>
                <Field label="Jadwal" htmlFor={id("schedule")} optional>
                    <Input id={id("schedule")} value={training.schedule ?? ""} onChange={set("schedule")} maxLength={100} placeholder="Sabtu, 09.00–12.00" />
                </Field>
                <Field label="Lokasi" htmlFor={id("location")} optional>
                    <Input id={id("location")} value={training.location ?? ""} onChange={set("location")} maxLength={120} />
                </Field>
                <Field label="Keterangan" htmlFor={id("description")} optional className="sm:col-span-2">
                    <Textarea id={id("description")} value={training.description ?? ""} onChange={set("description")} maxLength={500} rows={2} />
                </Field>
                <Field label="Tautan daftar" htmlFor={id("url")} optional className="sm:col-span-2">
                    <Input id={id("url")} type="url" inputMode="url" value={training.url ?? ""} onChange={set("url")} maxLength={300} placeholder="https://" />
                </Field>
                <div className="flex flex-wrap items-center justify-between gap-2 sm:col-span-2">
                    <ToggleRow label="Tampilkan di halaman depan" checked={training.active} onChange={(active) => onChange({ ...training, active })} />
                    <Button type="button" variant="ghost" onClick={onRemove}>
                        <Trash2Icon /> Hapus
                    </Button>
                </div>
            </div>
        </fieldset>
    );
}

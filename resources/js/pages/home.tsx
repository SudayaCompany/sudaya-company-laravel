import { Deferred, Head, Link } from "@inertiajs/react";
import {
    ArrowUpRightIcon,
    CalendarDaysIcon,
    GraduationCapIcon,
    HeartHandshakeIcon,
    MailIcon,
    MenuIcon,
    MapPinIcon,
    MessageCircleIcon,
    ShoppingBagIcon,
    StarIcon,
    SproutIcon,
    XIcon,
} from "lucide-react";
import { type ReactNode, useState } from "react";

import { Brand } from "@/components/brand";
import { buttonVariants } from "@/components/ui/button";
import { Skeleton } from "@/components/ui/skeleton";
import { cn } from "@/lib/utils";

type Featured = {
    id: string;
    name: string;
    imageUrl: string | null;
};
type Cafe = {
    outlet: {
        code: string;
        name: string;
        address: string | null;
        latitude: number | null;
        longitude: number | null;
    };
    featured: Featured[];
    feedback: { count: number; average: number | null };
} | null;
type Training = {
    title: string;
    schedule: string | null;
    location: string | null;
    description: string | null;
    url: string | null;
    imageUrl: string | null;
};
type Site = {
    about: string;
    programs: { title: string; body: string; url: string | null }[];
    donationUrl: string | null;
    whatsapp: string | null;
    instagram: string | null;
    youtube: string | null;
    shopee: string | null;
    tiktok: string | null;
    email: string | null;
    trainings: Training[];
    links: {
        whatsapp: string | null;
        instagram: string | null;
        youtube: string | null;
        email: string | null;
    };
} | null;

const STEPS = [
    {
        title: "Scan QR atau buka menu",
        body: "QR ada di meja. Bisa juga langsung dari HP lewat halaman menu.",
    },
    {
        title: "Pilih & kirim pesanan",
        body: "Atur ukuran, gula, dan es. Total dihitung otomatis.",
    },
    {
        title: "Bayar QRIS atau tunai",
        body: "QRIS dari HP, tunai di kasir, atau tunai saat pesanan diantar ke meja.",
    },
    {
        title: "Pesanan siap",
        body: "Status pesanan tampil di HP-mu dan berubah sendiri saat pesanan siap.",
    },
];

const PROGRAM_ICONS = [GraduationCapIcon, SproutIcon];
const CTA = "rounded-full bg-brand text-brand-foreground hover:bg-brand/90";
const EXTERNAL = { target: "_blank", rel: "noopener noreferrer" } as const;
const BARISTA_TRAINING_GALLERY = [
    {
        src: "/images/barista-training-2026-05-08/DSC06780.jpg",
        alt: "Peserta pelatihan barista berfoto bersama",
    },
    {
        src: "/images/barista-training-2026-05-08/DSC06698.jpg",
        alt: "Peserta menyimak praktik menyeduh kopi",
    },
    {
        src: "/images/barista-training-2026-05-08/DSC06652.jpg",
        alt: "Peserta berlatih menggunakan penggiling kopi",
    },
    {
        src: "/images/barista-training-2026-05-08/DSC06636.jpg",
        alt: "Peserta mempraktikkan penyeduhan kopi",
    },
    {
        src: "/images/barista-training-2026-05-08/DSC06605.jpg",
        alt: "Instruktur menjelaskan alat seduh kepada peserta",
    },
];

/** Tautan berbagi per program; bila belum ada satu pun, pakai tautan sedekah umum. */
function donationLinks(site: Site): { label: string; url: string }[] {
    if (!site) return [];
    const perProgram = site.programs.flatMap((p) =>
        p.url ? [{ label: `Berbagi untuk ${p.title}`, url: p.url }] : [],
    );
    if (perProgram.length) return perProgram;
    return site.donationUrl
        ? [{ label: "Sedekah lewat Sahabat Berbagi", url: site.donationUrl }]
        : [];
}

/** Halaman depan Sudaya Coffee: publik tanpa login. Konten program/kontak diatur di Admin → Konten situs. */
export default function Home({ cafe, site }: { cafe?: Cafe; site?: Site }) {
    const orderHref = cafe ? `/order?outlet=${cafe.outlet.code}` : "/order";
    const [menuOpen, setMenuOpen] = useState(false);
    const hasDonation = donationLinks(site ?? null).length > 0;
    // Tautan hanya tampil bila seksinya benar-benar ada di halaman.
    const navLinks = [
        ...(site ? [["#tentang", "Tentang"]] : []),
        ...(site?.programs.length ? [["#program", "Program"]] : []),
        ...(site ? [["#pelatihan", "Pelatihan"]] : []),
        [orderHref, "Menu kopi"],
        ["#kontak", "Kontak"],
    ];

    return (
        <div className="flex min-h-svh flex-1 flex-col bg-background">
            <Head title="Kopi yang tumbuh bersama petani" />

            {/* Navbar tetap terlihat saat halaman di-scroll. */}
            <nav
                aria-label="Utama"
                className="sticky top-0 z-50 border-b border-white/10 bg-espresso/95 text-white backdrop-blur"
            >
                <div className="mx-auto flex w-full max-w-6xl items-center justify-between gap-2 px-4 py-3 sm:gap-4 sm:px-6">
                    <Link
                        href="/"
                        className="rounded-md text-xl focus-visible:ring-3 focus-visible:ring-ring/50 focus-visible:outline-none"
                    >
                        <Brand tone="light" />
                    </Link>
                    <div className="flex items-center gap-1 text-sm">
                        {navLinks.map(([href, label]) => (
                            <a
                                key={href}
                                href={href}
                                className="hidden rounded-full px-3 py-2 text-white/75 transition-colors hover:text-white lg:inline"
                            >
                                {label}
                            </a>
                        ))}
                        {/* HP & tablet: tautan seksi dibuka lewat tombol berlabel, bukan disembunyikan. */}
                        <button
                            type="button"
                            aria-expanded={menuOpen}
                            aria-controls="menu-utama"
                            onClick={() => setMenuOpen((open) => !open)}
                            className="inline-flex h-11 items-center gap-1.5 rounded-lg border border-white/20 px-3 font-medium focus-visible:ring-3 focus-visible:ring-ring/50 focus-visible:outline-none lg:hidden"
                        >
                            {menuOpen ? (
                                <XIcon className="size-4" aria-hidden />
                            ) : (
                                <MenuIcon className="size-4" aria-hidden />
                            )}
                            Menu
                        </button>
                        <Link
                            href={orderHref}
                            className={cn(
                                buttonVariants({ size: "sm" }),
                                CTA,
                                "ml-1 h-11 px-4",
                            )}
                        >
                            Pesan
                        </Link>
                    </div>
                </div>
                {menuOpen ? (
                    <ul
                        id="menu-utama"
                        className="mx-auto grid w-full max-w-6xl grid-cols-2 gap-x-4 border-t border-white/10 px-4 py-2 sm:px-6 lg:hidden"
                    >
                        {navLinks.map(([href, label]) => (
                            <li key={href}>
                                <a
                                    href={href}
                                    onClick={() => setMenuOpen(false)}
                                    className="flex min-h-11 items-center rounded-md text-base text-white/85 hover:text-white"
                                >
                                    {label}
                                </a>
                            </li>
                        ))}
                    </ul>
                ) : null}
            </nav>

            <header className="relative isolate overflow-hidden bg-espresso text-white">
                <div
                    className="pointer-events-none absolute -top-32 -right-24 -z-10 size-[28rem] rounded-full bg-brand/30 blur-3xl"
                    aria-hidden
                />
                <div
                    className="pointer-events-none absolute -bottom-40 -left-24 -z-10 size-[24rem] rounded-full bg-leaf/25 blur-3xl"
                    aria-hidden
                />

                <div className="mx-auto grid w-full max-w-6xl items-center gap-12 px-4 pt-8 pb-14 sm:px-6 sm:pb-20 lg:grid-cols-[1.1fr_1fr] lg:pt-16 lg:pb-28">
                    <div className="flex min-w-0 flex-col gap-6">
                        <h1 className="font-display text-[2.75rem] leading-[1.05] font-semibold tracking-tight text-balance sm:text-6xl lg:text-7xl">
                            Kopi enak,{" "}
                            <span className="text-brand italic">
                                tumbuh bersama
                            </span>{" "}
                            petani
                        </h1>
                        <p className="max-w-xl text-lg leading-relaxed text-white/80">
                            Pesan dari meja lewat QR atau langsung dari HP.
                            Setiap cangkir ikut mendukung program pelatihan kopi
                            dan pemberdayaan petani kopi Sudaya.
                        </p>
                        <div className="flex flex-wrap gap-3">
                            <Link
                                href={orderHref}
                                className={cn(
                                    buttonVariants({ size: "lg" }),
                                    CTA,
                                    "h-12 px-6 text-base",
                                )}
                            >
                                Lihat menu & pesan
                            </Link>
                            {hasDonation ? (
                                <a
                                    href="#sedekah"
                                    className={cn(
                                        buttonVariants({
                                            size: "lg",
                                            variant: "outline",
                                        }),
                                        "h-12 border-leaf/60 bg-transparent px-6 text-base text-white hover:bg-white/10 hover:text-white dark:bg-transparent",
                                    )}
                                >
                                    <HeartHandshakeIcon className="text-leaf" />{" "}
                                    Ikut berbagi
                                </a>
                            ) : null}
                        </div>
                    </div>
                    <Deferred
                        data="cafe"
                        fallback={<HeroGallery items={null} />}
                    >
                        <HeroGallery items={cafe?.featured ?? []} />
                    </Deferred>
                </div>
            </header>

            <Deferred data="site" fallback={<SiteSkeleton />}>
                <SiteSections site={site ?? null} />
            </Deferred>

            <section id="cara-pesan" className="scroll-mt-20">
                <div className="mx-auto w-full max-w-6xl px-4 py-12 sm:px-6 sm:py-16 lg:py-20">
                    <SectionTitle
                        eyebrow="Cara pesan"
                        title="Empat langkah, tanpa ribet"
                    />
                    {/* Daftar bernomor: urutan langkah adalah isinya, jadi angkanya yang ditonjolkan. */}
                    <ol className="mt-8 grid gap-x-8 sm:grid-cols-2 lg:grid-cols-4">
                        {STEPS.map((step, index) => (
                            <li
                                key={step.title}
                                className="flex gap-4 border-t py-5 lg:flex-col lg:gap-3"
                            >
                                <span
                                    className="w-8 shrink-0 font-display text-4xl leading-none font-semibold text-brand-strong tabular-nums"
                                    aria-hidden
                                >
                                    {index + 1}
                                </span>
                                <div className="flex flex-col gap-1">
                                    <h3 className="text-lg font-semibold">
                                        {step.title}
                                    </h3>
                                    <p className="text-sm leading-relaxed text-muted-foreground">
                                        {step.body}
                                    </p>
                                </div>
                            </li>
                        ))}
                    </ol>
                </div>
            </section>

            <Deferred
                data="cafe"
                fallback={<ReviewSection cafe={null} loading />}
            >
                <ReviewSection cafe={cafe ?? null} />
            </Deferred>

            <section id="lokasi" className="scroll-mt-20 bg-cream">
                <div className="mx-auto w-full max-w-6xl px-4 py-12 sm:px-6 sm:py-16 lg:py-20">
                    <div className="grid gap-6 lg:grid-cols-[0.85fr_1.15fr]">
                        <div className="flex flex-col items-start justify-between gap-6 rounded-3xl bg-espresso p-6 text-white sm:p-12">
                            <div className="flex flex-col gap-3">
                                <p className="text-sm font-medium text-leaf">
                                    Kunjungi kami
                                </p>
                                <Deferred
                                    data="cafe"
                                    fallback={
                                        <Skeleton className="h-10 w-64 bg-white/10" />
                                    }
                                >
                                    <Visit cafe={cafe ?? null} />
                                </Deferred>
                            </div>
                            <Link
                                href={orderHref}
                                className={cn(
                                    buttonVariants({ size: "lg" }),
                                    CTA,
                                    "h-12 w-fit px-6 text-base",
                                )}
                            >
                                Pesan sekarang
                            </Link>
                        </div>
                        <Deferred
                            data="cafe"
                            fallback={
                                <Skeleton className="min-h-88 rounded-3xl" />
                            }
                        >
                            <MapPanel cafe={cafe ?? null} />
                        </Deferred>
                    </div>
                </div>
            </section>

            <Deferred data="site" fallback={<FooterShell site={null} />}>
                <FooterShell site={site ?? null} />
            </Deferred>
        </div>
    );
}

function ReviewSection({ cafe, loading }: { cafe: Cafe; loading?: boolean }) {
    // Tanpa outlet tidak ada yang bisa diulas: seksi tidak ditampilkan.
    if (!cafe && !loading) return null;
    const average = cafe?.feedback.average ?? null;
    const hasReviews = !!cafe && cafe.feedback.count > 0 && average !== null;

    return (
        <section id="ulasan" className="scroll-mt-20 border-t">
            <div className="mx-auto grid w-full max-w-6xl gap-8 px-4 py-12 sm:px-6 sm:py-16 lg:grid-cols-[1fr_auto] lg:items-end lg:py-20">
                <div className="flex flex-col gap-5">
                    <h2 className="font-display text-3xl font-semibold tracking-tight text-balance sm:text-4xl">
                        Ulasan pelanggan Sudaya
                    </h2>
                    {!cafe ? (
                        <Skeleton className="h-20 w-64" />
                    ) : hasReviews ? (
                        <div className="flex flex-wrap items-end gap-x-5 gap-y-3">
                            <p className="font-display text-7xl leading-none font-semibold tracking-tight tabular-nums sm:text-8xl">
                                {average.toLocaleString("id-ID")}
                                <span className="ml-2 text-2xl text-muted-foreground">
                                    / 5
                                </span>
                            </p>
                            <div className="flex flex-col gap-1.5 pb-1">
                                <p
                                    className="flex gap-1 text-brand"
                                    aria-label={`Rata-rata ${average} dari 5 bintang`}
                                >
                                    {[1, 2, 3, 4, 5].map((star) => (
                                        <StarIcon
                                            key={star}
                                            aria-hidden
                                            className={cn(
                                                "size-6",
                                                average >= star
                                                    ? "fill-current"
                                                    : "text-muted-foreground/30",
                                            )}
                                        />
                                    ))}
                                </p>
                                <p className="text-sm text-muted-foreground">
                                    {cafe.feedback.count.toLocaleString("id-ID")}{" "}
                                    ulasan pelanggan
                                </p>
                            </div>
                        </div>
                    ) : (
                        <p className="max-w-md text-lg leading-relaxed text-muted-foreground">
                            Belum ada ulasan. Jadilah yang pertama menilai kopi
                            dan pelayanan kami.
                        </p>
                    )}
                </div>
                {cafe ? (
                    <div className="flex flex-col items-start gap-3 border-t pt-6 lg:max-w-xs lg:border-t-0 lg:border-l lg:pt-0 lg:pl-8">
                        <p className="text-lg font-semibold">Sudah mampir?</p>
                        <p className="text-sm leading-relaxed text-muted-foreground">
                            Ceritakan pengalamanmu. Ulasanmu membantu kami
                            menyajikan kopi yang lebih baik.
                        </p>
                        <a
                            href={`/feedback?outlet=${encodeURIComponent(cafe.outlet.code)}`}
                            className={cn(
                                buttonVariants({ size: "lg" }),
                                CTA,
                                "h-12 px-6 text-base",
                            )}
                        >
                            <StarIcon aria-hidden />
                            Beri ulasan
                        </a>
                    </div>
                ) : null}
            </div>
        </section>
    );
}

function MapPanel({ cafe }: { cafe: Cafe }) {
    const latitude = cafe?.outlet.latitude;
    const longitude = cafe?.outlet.longitude;
    const coordinates =
        latitude !== null &&
        latitude !== undefined &&
        longitude !== null &&
        longitude !== undefined
            ? `${latitude},${longitude}`
            : null;
    const query =
        coordinates ??
        [cafe?.outlet.name ?? "Sudaya Coffee", cafe?.outlet.address]
            .filter(Boolean)
            .join(" ");
    const mapsUrl = `https://www.google.com/maps/dir/?api=1&destination=${encodeURIComponent(query)}`;
    const embedUrl = `https://maps.google.com/maps?q=${encodeURIComponent(query)}&output=embed`;

    return (
        <div className="flex flex-col overflow-hidden rounded-3xl border bg-card">
            <iframe
                title={`Peta ${cafe?.outlet.name ?? "Sudaya Coffee"}`}
                src={embedUrl}
                loading="lazy"
                className="h-72 w-full border-0 sm:h-80 lg:h-auto lg:min-h-80 lg:flex-1"
                referrerPolicy="strict-origin-when-cross-origin"
            />
            {/* Di bawah peta, bukan melayang di atasnya: kontrol dan atribusi Google tetap terlihat. */}
            <div className="flex flex-col gap-3 border-t p-4 sm:flex-row sm:items-center sm:justify-between">
                <p className="flex items-start gap-2 text-sm font-medium">
                    <MapPinIcon
                        className="mt-0.5 size-4 shrink-0 text-leaf-strong"
                        aria-hidden
                    />
                    {cafe?.outlet.address ?? "Lokasi Sudaya Coffee"}
                </p>
                <a
                    href={mapsUrl}
                    {...EXTERNAL}
                    className={cn(
                        buttonVariants(),
                        CTA,
                        "h-11 shrink-0 px-5",
                    )}
                >
                    Petunjuk arah <ArrowUpRightIcon aria-hidden />
                </a>
            </div>
        </div>
    );
}

function SectionTitle({
    eyebrow,
    title,
    children,
    tone = "brand",
}: {
    eyebrow?: string;
    title: string;
    children?: ReactNode;
    tone?: "brand" | "leaf";
}) {
    return (
        <div className="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
            <div className="flex flex-col gap-2">
                {/* Oranye/hijau hanya sebagai garis: teks berwarna di latar terang tidak memenuhi kontras 4,5:1. */}
                {eyebrow ? (
                    <p className="flex items-center gap-2 text-sm font-semibold text-muted-foreground">
                        <span
                            className={cn(
                                "h-0.5 w-6 rounded-full",
                                tone === "leaf" ? "bg-leaf" : "bg-brand",
                            )}
                            aria-hidden
                        />
                        {eyebrow}
                    </p>
                ) : null}
                <h2 className="font-display text-3xl font-semibold tracking-tight text-balance sm:text-4xl">
                    {title}
                </h2>
            </div>
            {children}
        </div>
    );
}

/** Tentang, ajakan sedekah, program, galeri pelatihan, dan info pelatihan. Teks dari Admin → Konten situs. */
function SiteSections({ site }: { site: Site }) {
    if (!site) return null;
    const donations = donationLinks(site);
    return (
        <>
            <section id="tentang" className="scroll-mt-20">
                <div className="mx-auto grid w-full max-w-6xl items-center gap-10 px-4 py-12 sm:px-6 sm:py-16 lg:grid-cols-2 lg:py-20">
                    <div className="flex flex-col gap-5">
                        <SectionTitle title="Tentang Sudaya Coffee" />
                        {site.about.split(/\n+/).map((paragraph, index) => (
                            <p
                                key={index}
                                className="text-lg leading-relaxed text-muted-foreground"
                            >
                                {paragraph}
                            </p>
                        ))}
                    </div>
                    <figure className="overflow-hidden rounded-3xl border bg-cream">
                        <picture>
                            <source
                                type="image/webp"
                                srcSet="/images/program-petani-kopi-900.webp 900w, /images/program-petani-kopi.webp 1600w"
                                sizes="(min-width: 1024px) 560px, 100vw"
                            />
                            <img
                                src="/images/program-petani-kopi-900.jpg"
                                srcSet="/images/program-petani-kopi-900.jpg 900w, /images/program-petani-kopi.jpg 1600w"
                                sizes="(min-width: 1024px) 560px, 100vw"
                                width={900}
                                height={600}
                                loading="lazy"
                                alt="Kegiatan pemberdayaan petani kopi"
                                className="aspect-[3/2] w-full object-cover"
                            />
                        </picture>
                        <figcaption className="px-5 py-3 text-sm text-muted-foreground">
                            Kegiatan pemberdayaan petani kopi
                        </figcaption>
                    </figure>
                </div>
            </section>

            {donations.length ? (
                <section
                    id="sedekah"
                    className="scroll-mt-20 px-4 pb-12 sm:px-6 sm:pb-16 lg:pb-20"
                >
                    <div className="mx-auto grid w-full max-w-6xl items-center gap-6 rounded-3xl bg-espresso p-6 text-white sm:p-12 lg:grid-cols-[1fr_auto]">
                        <div className="flex flex-col gap-3">
                            <p className="flex items-center gap-2 text-sm font-medium text-leaf">
                                <HeartHandshakeIcon
                                    className="size-4"
                                    aria-hidden
                                />{" "}
                                Sedekah untuk program Sudaya
                            </p>
                            <h2 className="font-display text-3xl font-semibold tracking-tight text-balance sm:text-4xl">
                                Ikut berbagi bersama Sudaya
                            </h2>
                            <p className="max-w-2xl text-white/80">
                                Sedekah Anda disalurkan langsung lewat Sahabat
                                Berbagi. Anda akan diarahkan ke situs Sahabat
                                Berbagi untuk berdonasi.
                            </p>
                        </div>
                        <div className="flex flex-col gap-3">
                            {donations.map((d) => (
                                <a
                                    key={d.url}
                                    href={d.url}
                                    {...EXTERNAL}
                                    className={cn(
                                        buttonVariants({ size: "lg" }),
                                        CTA,
                                        "h-auto min-h-12 w-full px-6 py-3 text-base whitespace-normal sm:w-fit",
                                    )}
                                    data-testid="donation-link"
                                >
                                    {d.label} <ArrowUpRightIcon />
                                </a>
                            ))}
                        </div>
                    </div>
                </section>
            ) : null}

            {site.programs.length ? (
                <section id="program" className="scroll-mt-20 bg-leaf-soft">
                    <div className="mx-auto w-full max-w-6xl px-4 py-12 sm:px-6 sm:py-16 lg:py-20">
                        <SectionTitle
                            eyebrow="Program Sudaya"
                            title="Lebih dari secangkir kopi"
                            tone="leaf"
                        />
                        <ul className="mt-10 grid gap-4 md:grid-cols-2">
                            {site.programs.map((program, index) => {
                                const Icon =
                                    PROGRAM_ICONS[index % PROGRAM_ICONS.length];
                                return (
                                    <li
                                        key={`${program.title}-${index}`}
                                        className="flex flex-col gap-4 rounded-3xl border bg-background p-6 sm:p-8"
                                    >
                                        <span
                                            className="flex size-14 items-center justify-center rounded-2xl bg-leaf text-leaf-foreground"
                                        >
                                            <Icon
                                                className="size-6"
                                                aria-hidden
                                            />
                                        </span>
                                        <h3 className="font-display text-2xl font-semibold">
                                            {program.title}
                                        </h3>
                                        <p className="leading-relaxed text-muted-foreground">
                                            {program.body}
                                        </p>
                                        {program.url ? (
                                            <a
                                                href={program.url}
                                                {...EXTERNAL}
                                                className={cn(
                                                    buttonVariants(),
                                                    CTA,
                                                    "mt-auto h-11 w-fit px-5",
                                                )}
                                            >
                                                <HeartHandshakeIcon /> Ikut
                                                berbagi{" "}
                                                <ArrowUpRightIcon />
                                            </a>
                                        ) : null}
                                    </li>
                                );
                            })}
                        </ul>
                    </div>
                </section>
            ) : null}

            <section
                id="galeri-pelatihan"
                className="scroll-mt-20 bg-cream"
            >
                <div className="mx-auto w-full max-w-6xl px-4 py-12 sm:px-6 sm:py-16 lg:py-20">
                    <SectionTitle
                        eyebrow="Dokumentasi · 08 Mei 2026"
                        title="Galeri Pelatihan Barista"
                    />
                    {/* Foto pertama (foto bersama) 2×2, empat lainnya mengisi sisanya: rapi di 2 dan 4 kolom. */}
                    <ul className="mt-8 grid grid-cols-2 gap-3 sm:mt-10 sm:gap-4 lg:grid-cols-4">
                        {BARISTA_TRAINING_GALLERY.map((photo, index) => (
                            <li
                                key={photo.src}
                                className={cn(
                                    "overflow-hidden rounded-2xl border bg-card sm:rounded-3xl",
                                    index === 0 && "col-span-2 row-span-2",
                                )}
                            >
                                <img
                                    src={photo.src}
                                    alt={photo.alt}
                                    loading="lazy"
                                    decoding="async"
                                    className="aspect-[4/3] size-full object-cover"
                                />
                            </li>
                        ))}
                    </ul>
                </div>
            </section>

            <section id="pelatihan" className="scroll-mt-20 bg-cream">
                <div className="mx-auto w-full max-w-6xl px-4 py-12 sm:px-6 sm:py-16 lg:py-20">
                    <SectionTitle
                        eyebrow="Info pelatihan"
                        title="Belajar kopi bersama Sudaya"
                    />
                    {site.trainings.length ? (
                        <ul
                            className="mt-10 grid gap-4 md:grid-cols-2 lg:grid-cols-3"
                            data-testid="trainings"
                        >
                            {site.trainings.map((training, index) => (
                                <li
                                    key={`${training.title}-${index}`}
                                    className="flex flex-col gap-3 overflow-hidden rounded-3xl border bg-background p-6 shadow-sm transition-shadow hover:shadow-md"
                                >
                                    {training.imageUrl ? (
                                        <img
                                            src={training.imageUrl}
                                            alt=""
                                            loading="lazy"
                                            className="-mx-6 -mt-6 mb-1 aspect-[4/3] w-[calc(100%+3rem)] max-w-none object-cover"
                                        />
                                    ) : (
                                        <span className="mb-1 flex size-14 items-center justify-center rounded-2xl bg-brand text-brand-foreground">
                                            <GraduationCapIcon
                                                className="size-6"
                                                aria-hidden
                                            />
                                        </span>
                                    )}
                                    <h3 className="font-display text-2xl leading-snug font-semibold">
                                        {training.title}
                                    </h3>
                                    {training.schedule ? (
                                        <p className="flex items-start gap-2 text-sm">
                                            <CalendarDaysIcon
                                                className="mt-0.5 size-4 shrink-0 text-brand-strong"
                                                aria-hidden
                                            />{" "}
                                            {training.schedule}
                                        </p>
                                    ) : null}
                                    {training.location ? (
                                        <p className="flex items-start gap-2 text-sm">
                                            <MapPinIcon
                                                className="mt-0.5 size-4 shrink-0 text-leaf-strong"
                                                aria-hidden
                                            />{" "}
                                            {training.location}
                                        </p>
                                    ) : null}
                                    {training.description ? (
                                        <p className="text-sm leading-relaxed whitespace-pre-line text-muted-foreground">
                                            {training.description}
                                        </p>
                                    ) : null}
                                    {training.url &&
                                    !training.schedule &&
                                    !training.location &&
                                    !training.description ? (
                                        <p className="text-sm leading-relaxed text-muted-foreground">
                                            Jadwal dan detail pelatihan ada di
                                            halaman pendaftaran.
                                        </p>
                                    ) : null}
                                    {training.url ? (
                                        <a
                                            href={training.url}
                                            {...EXTERNAL}
                                            className={cn(
                                                buttonVariants(),
                                                CTA,
                                                "mt-auto h-11 w-fit px-5",
                                            )}
                                        >
                                            Daftar <ArrowUpRightIcon />
                                        </a>
                                    ) : null}
                                </li>
                            ))}
                        </ul>
                    ) : (
                        <div className="mt-8 flex flex-col items-start gap-3 rounded-3xl border border-dashed p-8">
                            <GraduationCapIcon
                                className="size-8 text-muted-foreground"
                                aria-hidden
                            />
                            <p className="max-w-xl text-muted-foreground">
                                Jadwal pelatihan berikutnya segera diumumkan di
                                halaman ini.
                            </p>
                            {site.links.whatsapp ? (
                                <a
                                    href={site.links.whatsapp}
                                    {...EXTERNAL}
                                    className={cn(
                                        buttonVariants({ variant: "outline" }),
                                        "h-11 px-5",
                                    )}
                                >
                                    <MessageCircleIcon /> Tanya jadwal lewat
                                    WhatsApp
                                </a>
                            ) : null}
                        </div>
                    )}
                </div>
            </section>
        </>
    );
}

function SiteSkeleton() {
    return (
        <div className="mx-auto flex w-full max-w-6xl flex-col gap-6 px-4 py-12 sm:px-6 sm:py-16">
            <Skeleton className="h-10 w-72" />
            <Skeleton className="h-28 w-full max-w-2xl" />
            <div className="grid gap-4 md:grid-cols-2">
                <Skeleton className="h-48 rounded-3xl" />
                <Skeleton className="h-48 rounded-3xl" />
            </div>
        </div>
    );
}

function InstagramGlyph({ className }: { className?: string }) {
    return (
        <svg
            viewBox="0 0 24 24"
            fill="none"
            stroke="currentColor"
            strokeWidth="2"
            strokeLinecap="round"
            strokeLinejoin="round"
            className={className}
            aria-hidden
        >
            <rect x="3" y="3" width="18" height="18" rx="5" />
            <circle cx="12" cy="12" r="4" />
            <circle
                cx="17.5"
                cy="6.5"
                r="0.75"
                fill="currentColor"
                stroke="none"
            />
        </svg>
    );
}

function TiktokGlyph({ className }: { className?: string }) {
    return (
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" className={className} aria-hidden>
            <path d="M14 3v11.5a3.5 3.5 0 1 1-3.5-3.5" />
            <path d="M14 3c.4 2.6 2.2 4.4 5 4.7" />
        </svg>
    );
}

function YoutubeGlyph({ className }: { className?: string }) {
    return (
        <svg
            viewBox="0 0 24 24"
            fill="none"
            stroke="currentColor"
            strokeWidth="2"
            strokeLinecap="round"
            strokeLinejoin="round"
            className={className}
            aria-hidden
        >
            <rect x="2.5" y="5" width="19" height="14" rx="4" />
            <path d="m10 9.5 5 2.5-5 2.5z" fill="currentColor" />
        </svg>
    );
}

function FooterShell({ site }: { site: Site }) {
    const contacts = site
        ? [
              site.links.whatsapp
                  ? {
                        href: site.links.whatsapp,
                        label: `WhatsApp ${formatPhone(site.whatsapp)}`,
                        icon: (
                            <MessageCircleIcon className="size-4" aria-hidden />
                        ),
                        external: true,
                    }
                  : null,
              site.links.instagram
                  ? {
                        href: site.links.instagram,
                        label: `Instagram @${site.instagram}`,
                        icon: <InstagramGlyph className="size-4" />,
                        external: true,
                    }
                  : null,
              site.links.youtube
                  ? {
                        href: site.links.youtube,
                        label: `YouTube @${site.youtube}`,
                        icon: <YoutubeGlyph className="size-4" />,
                        external: true,
                    }
                  : null,
              site.shopee
                  ? {
                        href: site.shopee,
                        label: "Pesan di ShopeeFood",
                        icon: <ShoppingBagIcon className="size-4" aria-hidden />,
                        external: true,
                    }
                  : null,
              site.tiktok
                  ? {
                        href: site.tiktok,
                        label: "TikTok Sudaya Coffee",
                        icon: <TiktokGlyph className="size-4" />,
                        external: true,
                    }
                  : null,
              site.links.email
                  ? {
                        href: site.links.email,
                        label: site.email ?? "",
                        icon: <MailIcon className="size-4" aria-hidden />,
                        external: false,
                    }
                  : null,
          ].filter((c) => c !== null)
        : [];

    return (
        <footer id="kontak" className="scroll-mt-20 border-t bg-cream">
            <div className="mx-auto grid w-full max-w-6xl gap-10 px-4 py-12 sm:px-6 md:grid-cols-[1.4fr_1fr_1fr]">
                <div className="flex flex-col gap-4">
                    <Brand className="text-2xl" />
                    <p className="max-w-sm text-sm leading-relaxed text-muted-foreground">
                        Kedai kopi dengan program pelatihan kopi dan
                        pemberdayaan petani kopi.
                    </p>
                </div>
                <div className="flex flex-col gap-3">
                    <h2 className="text-sm font-semibold">Kontak</h2>
                    {contacts.length ? (
                        <ul className="flex flex-col gap-1 text-sm">
                            {contacts.map((contact) => (
                                <li key={contact.href}>
                                    <a
                                        href={contact.href}
                                        {...(contact.external ? EXTERNAL : {})}
                                        className="inline-flex min-h-11 min-w-11 items-center gap-2 rounded-md break-words text-muted-foreground transition-colors hover:text-foreground"
                                    >
                                        {contact.icon}
                                        {contact.label}
                                    </a>
                                </li>
                            ))}
                        </ul>
                    ) : (
                        <p className="text-sm text-muted-foreground">
                            Kontak segera diumumkan. Kunjungi outlet kami untuk
                            informasi.
                        </p>
                    )}
                </div>
                <div className="flex flex-col gap-3">
                    <h2 className="text-sm font-semibold">Jelajahi</h2>
                    <ul className="flex flex-col text-sm">
                        {[
                            ...(site?.programs.length
                                ? [["#program", "Program"]]
                                : []),
                            ...(site ? [["#pelatihan", "Info pelatihan"]] : []),
                            ["/order", "Menu"],
                            ...(donationLinks(site).length
                                ? [["#sedekah", "Sedekah"]]
                                : []),
                        ].map(([href, label]) => (
                            <li key={href}>
                                <a
                                    href={href}
                                    className="inline-flex min-h-11 min-w-11 items-center text-muted-foreground transition-colors hover:text-foreground"
                                >
                                    {label}
                                </a>
                            </li>
                        ))}
                    </ul>
                </div>
            </div>
            <div className="border-t">
                <p className="mx-auto w-full max-w-6xl px-4 py-5 text-xs text-muted-foreground sm:px-6">
                    © {new Date().getFullYear()} Sudaya Coffee
                </p>
            </div>
        </footer>
    );
}

/** 6281234567890 → 0812-3456-7890 untuk dibaca manusia. */
function formatPhone(international: string | null) {
    if (!international) return "";
    const local = international.startsWith("62")
        ? `0${international.slice(2)}`
        : international;
    return local.replace(/^(\d{4})(\d{4})(\d+)$/, "$1-$2-$3");
}

/** Foto menu asli bila ada; tanpa foto, ilustrasi logo Sudaya. */
function HeroGallery({ items }: { items: Featured[] | null }) {
    if (items === null) {
        return (
            <Skeleton className="aspect-square w-full max-w-md justify-self-center rounded-3xl bg-white/5 lg:justify-self-end" />
        );
    }
    const photos = items.filter((p) => p.imageUrl).slice(0, 3);
    if (photos.length === 0) {
        return (
            <div
                className="relative hidden aspect-square w-full max-w-md justify-self-center sm:block lg:justify-self-end"
                aria-hidden
            >
                <div className="absolute inset-6 rounded-full border border-white/10" />
                <div className="absolute inset-16 rounded-full border border-leaf/20" />
                <div className="absolute inset-0 flex items-center justify-center">
                    <span className="flex size-56 items-center justify-center rounded-full bg-white shadow-2xl shadow-brand/30">
                        <img
                            src="/images/logo-mark.png"
                            alt=""
                            width={160}
                            height={158}
                            className="w-36"
                        />
                    </span>
                </div>
            </div>
        );
    }
    return (
        <div className="grid w-full max-w-md grid-cols-2 gap-3 justify-self-center lg:justify-self-end">
            {photos.map((photo, index) => (
                <figure
                    key={photo.id}
                    className={cn(
                        "relative overflow-hidden rounded-3xl bg-white/5",
                        photos.length === 1
                            ? "col-span-2 aspect-[4/3]"
                            : index === 0
                              ? "row-span-2 aspect-[3/5]"
                              : "aspect-square",
                        photos.length === 2 &&
                            index === 1 &&
                            "row-span-2 aspect-[3/5]",
                    )}
                >
                    <img
                        src={photo.imageUrl!}
                        alt={photo.name}
                        className="size-full object-cover"
                    />
                    <figcaption className="absolute inset-x-0 bottom-0 bg-gradient-to-t from-black/75 to-transparent p-3 pt-8 text-sm font-medium">
                        {photo.name}
                    </figcaption>
                </figure>
            ))}
        </div>
    );
}

function Visit({ cafe }: { cafe: Cafe }) {
    return (
        <>
            <h2 className="font-display text-3xl font-semibold tracking-tight sm:text-4xl">
                Sudaya Coffee
            </h2>
            {cafe?.outlet.address ? (
                <p className="flex items-start gap-2 text-white/80">
                    <MapPinIcon
                        className="mt-1 size-4 shrink-0 text-brand"
                        aria-hidden
                    />
                    {cafe.outlet.address}
                </p>
            ) : (
                <p className="text-white/80">
                    Scan QR di meja outlet untuk langsung memesan.
                </p>
            )}
        </>
    );
}

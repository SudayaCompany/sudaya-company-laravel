<?php

namespace App\Services\Outlets;

use App\Exceptions\AccessException;
use App\Models\User;
use App\Services\Audit\AuditContext;
use App\Services\Audit\AuditLogger;
use App\Services\Catalog\CatalogInput;
use App\Services\Catalog\MenuImages;
use App\Services\Catalog\MenuImageStorage;
use App\Services\Catalog\Storefront;
use App\Services\Orders\Qris;
use App\Support\Access\AccessScope;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Pengaturan outlet sederhana (nama, alamat, prefix antrean, batas waktu bayar, status)
 * dan daftar meja resmi. Butuh `settings.manage` di outlet tersebut. Kode outlet tidak
 * bisa diubah karena tercetak di QR.
 */
final class OutletSettings
{
    public function __construct(private AuditLogger $audit, private Storefront $storefront, private MenuImageStorage $images) {}

    /** Outlet company actor yang boleh diatur, termasuk yang nonaktif (agar bisa diaktifkan lagi). */
    public function list(User $actor): array
    {
        return DB::table('outlets')
            ->where('company_id', $actor->company_id)
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'is_active'])
            ->filter(fn ($o) => $this->allowed($actor, $o->id))
            ->map(fn ($o) => [
                'id' => $o->id,
                'code' => $o->code,
                'name' => $o->name,
                'isActive' => (bool) $o->is_active,
                'tables' => DB::table('outlet_tables')->where('outlet_id', $o->id)->where('is_active', true)->count(),
            ])
            ->values()
            ->all();
    }

    public function get(User $actor, mixed $outletId): array
    {
        $outlet = $this->load($actor, $outletId);

        return [
            'outlet' => [
                'id' => $outlet->id,
                'code' => $outlet->code,
                'name' => $outlet->name,
                'address' => $outlet->address,
                'orderNumberPrefix' => $outlet->order_number_prefix,
                'pendingPaymentTtlMinutes' => (int) $outlet->pending_payment_ttl_minutes,
                'isActive' => (bool) $outlet->is_active,
                'qrisImageUrl' => MenuImages::url($outlet->qris_image_path),
                // Kode QRIS terbaca: pelanggan mendapat QR dengan nominal terisi otomatis.
                'qrisAutoAmount' => $outlet->qris_payload !== null,
            ],
            'tables' => DB::table('outlet_tables')
                ->where('outlet_id', $outlet->id)
                ->orderByRaw('length(number), number')
                ->get(['id', 'number', 'is_active', 'is_meeting'])
                ->map(fn ($t) => ['id' => $t->id, 'number' => $t->number, 'isActive' => (bool) $t->is_active, 'isMeeting' => (bool) $t->is_meeting])
                ->all(),
        ];
    }

    /** @return array{changed: list<string>} */
    public function update(User $actor, mixed $outletId, array $raw, AuditContext $context): array
    {
        $outlet = $this->load($actor, $outletId);
        $input = OutletInput::settings($raw);
        $before = [
            'name' => $outlet->name,
            'address' => $outlet->address,
            'orderNumberPrefix' => $outlet->order_number_prefix,
            'pendingPaymentTtlMinutes' => (int) $outlet->pending_payment_ttl_minutes,
            'isActive' => (bool) $outlet->is_active,
        ];
        $changed = array_keys(array_filter($input, fn ($value, $key) => $before[$key] !== $value, ARRAY_FILTER_USE_BOTH));
        if ($changed === []) {
            return ['changed' => []];
        }

        DB::transaction(function () use ($actor, $outlet, $input, $before, $changed, $context) {
            DB::table('outlets')->where('id', $outlet->id)->update([
                'name' => $input['name'],
                'address' => $input['address'],
                'order_number_prefix' => $input['orderNumberPrefix'],
                'pending_payment_ttl_minutes' => $input['pendingPaymentTtlMinutes'],
                'is_active' => $input['isActive'],
                'updated_at' => DB::raw('now()'),
            ]);
            $this->audit->record([
                'company_id' => $outlet->company_id,
                'brand_id' => $outlet->brand_id,
                'outlet_id' => $outlet->id,
                'actor_id' => $actor->id,
                'action' => 'outlet.updated',
                'entity_type' => 'outlet',
                'entity_id' => $outlet->id,
                'before' => array_intersect_key($before, array_flip($changed)),
                'after' => array_intersect_key($input, array_flip($changed)),
            ], $context);
        });
        // Nama dan status outlet ada di cache menu customer.
        $this->storefront->forgetOutlet($outlet->code, $outlet->brand_id);

        return ['changed' => $changed];
    }

    /** @return array{created: list<string>, existing: list<string>} */
    public function addTables(User $actor, mixed $outletId, mixed $raw, AuditContext $context, bool $isMeeting = false): array
    {
        $outlet = $this->load($actor, $outletId);
        $numbers = OutletInput::tableNumbers($raw);

        return DB::transaction(function () use ($actor, $outlet, $numbers, $context, $isMeeting) {
            $created = [];
            foreach ($numbers as $number) {
                // Nomor yang sudah ada (aktif maupun nonaktif) tidak diduplikasi.
                $row = DB::selectOne(
                    'insert into outlet_tables (company_id, outlet_id, number, is_meeting) values (?, ?, ?, ?) on conflict (outlet_id, number) do nothing returning number',
                    [$outlet->company_id, $outlet->id, $number, $isMeeting],
                );
                if ($row !== null) {
                    $created[] = $row->number;
                }
            }
            if ($created !== []) {
                $this->audit->record([
                    'company_id' => $outlet->company_id,
                    'brand_id' => $outlet->brand_id,
                    'outlet_id' => $outlet->id,
                    'actor_id' => $actor->id,
                    'action' => 'outlet_table.created',
                    'entity_type' => 'outlet',
                    'entity_id' => $outlet->id,
                    'after' => ['numbers' => $created, 'isMeeting' => $isMeeting],
                ], $context);
            }

            return ['created' => $created, 'existing' => array_values(array_diff($numbers, $created))];
        });
    }

    public function setTableActive(User $actor, mixed $tableId, mixed $isActive, AuditContext $context): array
    {
        if (! is_bool($isActive)) {
            throw new AccessException('invalid', 'Input tidak valid.');
        }
        [$table, $outlet] = $this->loadTable($actor, $tableId);
        if ((bool) $table->is_active === $isActive) {
            return ['number' => $table->number, 'isActive' => $isActive];
        }

        DB::transaction(function () use ($actor, $outlet, $table, $isActive, $context) {
            DB::table('outlet_tables')->where('id', $table->id)->update(['is_active' => $isActive, 'updated_at' => DB::raw('now()')]);
            $this->audit->record([
                'company_id' => $outlet->company_id,
                'brand_id' => $outlet->brand_id,
                'outlet_id' => $outlet->id,
                'actor_id' => $actor->id,
                'action' => 'outlet_table.status_changed',
                'entity_type' => 'outlet_table',
                'entity_id' => $table->id,
                'before' => ['number' => $table->number, 'isActive' => (bool) $table->is_active],
                'after' => ['number' => $table->number, 'isActive' => $isActive],
            ], $context);
        });

        return ['number' => $table->number, 'isActive' => $isActive];
    }

    /** Meja rapat: pesanan dari QR-nya langsung diproses, invoice langsung terbit, dibayar setelah rapat. */
    public function setTableMeeting(User $actor, mixed $tableId, mixed $isMeeting, AuditContext $context): array
    {
        if (! is_bool($isMeeting)) {
            throw new AccessException('invalid', 'Input tidak valid.');
        }
        [$table, $outlet] = $this->loadTable($actor, $tableId);
        if ((bool) $table->is_meeting !== $isMeeting) {
            DB::transaction(function () use ($actor, $outlet, $table, $isMeeting, $context) {
                DB::table('outlet_tables')->where('id', $table->id)->update(['is_meeting' => $isMeeting, 'updated_at' => DB::raw('now()')]);
                $this->audit->record([
                    'company_id' => $outlet->company_id,
                    'brand_id' => $outlet->brand_id,
                    'outlet_id' => $outlet->id,
                    'actor_id' => $actor->id,
                    'action' => 'outlet_table.kind_changed',
                    'entity_type' => 'outlet_table',
                    'entity_id' => $table->id,
                    'before' => ['number' => $table->number, 'isMeeting' => (bool) $table->is_meeting],
                    'after' => ['number' => $table->number, 'isMeeting' => $isMeeting],
                ], $context);
            });
        }

        return ['number' => $table->number, 'isMeeting' => $isMeeting];
    }

    /**
     * Ganti nama meja. QR lama berisi nama lama, jadi tidak dikenali lagi: cetak ulang QR meja ini.
     * Pesanan lama menyimpan nama meja sebagai teks dan tidak berubah.
     *
     * @return array{before: string, number: string}
     */
    public function renameTable(User $actor, mixed $tableId, mixed $rawName, AuditContext $context): array
    {
        [$table, $outlet] = $this->loadTable($actor, $tableId);
        $number = is_string($rawName) ? OutletInput::tableName($rawName) : '';
        if (preg_match(OutletInput::TABLE_PATTERN, $number) !== 1) {
            throw new AccessException('invalid', "Nama meja tidak valid. Gunakan huruf, angka, spasi, dan '-', maks 30 karakter.");
        }
        if ($number === $table->number) {
            return ['before' => $table->number, 'number' => $number];
        }

        DB::transaction(function () use ($actor, $outlet, $table, $number, $context) {
            $taken = DB::table('outlet_tables')->where('outlet_id', $outlet->id)->where('number', $number)->where('id', '<>', $table->id)->exists();
            if ($taken) {
                throw new AccessException('conflict', "Meja {$number} sudah ada di outlet ini.");
            }
            DB::table('outlet_tables')->where('id', $table->id)->update(['number' => $number, 'updated_at' => DB::raw('now()')]);
            $this->audit->record([
                'company_id' => $outlet->company_id, 'brand_id' => $outlet->brand_id, 'outlet_id' => $outlet->id, 'actor_id' => $actor->id,
                'action' => 'outlet_table.renamed', 'entity_type' => 'outlet_table', 'entity_id' => $table->id,
                'before' => ['number' => $table->number], 'after' => ['number' => $number],
            ], $context);
        });

        return ['before' => $table->number, 'number' => $number];
    }

    /** Hapus meja: QR meja ini tidak dikenali lagi. Pesanan lama tetap menyimpan nama mejanya. */
    public function deleteTable(User $actor, mixed $tableId, AuditContext $context): array
    {
        [$table, $outlet] = $this->loadTable($actor, $tableId);
        DB::transaction(function () use ($actor, $outlet, $table, $context) {
            DB::table('outlet_tables')->where('id', $table->id)->delete();
            $this->audit->record([
                'company_id' => $outlet->company_id, 'brand_id' => $outlet->brand_id, 'outlet_id' => $outlet->id, 'actor_id' => $actor->id,
                'action' => 'outlet_table.deleted', 'entity_type' => 'outlet_table', 'entity_id' => $table->id,
                'before' => ['number' => $table->number, 'isActive' => (bool) $table->is_active],
            ], $context);
        });

        return ['number' => $table->number];
    }

    /** @return array{0: object, 1: object} meja + outlet-nya, setelah cek izin outlet */
    private function loadTable(User $actor, mixed $tableId): array
    {
        $id = CatalogInput::uuid($tableId);
        $table = DB::table('outlet_tables')->where('id', $id)->where('company_id', $actor->company_id)->first()
            ?? throw new AccessException('not_found', 'Meja tidak ditemukan.');

        return [$table, $this->load($actor, $table->outlet_id)];
    }

    /** Meja rapat yang aktif di outlet itu. */
    public static function isMeetingTable(string $outletId, string $number): bool
    {
        return DB::table('outlet_tables')
            ->where('outlet_id', $outletId)
            ->where('number', strtoupper($number))
            ->where('is_active', true)
            ->where('is_meeting', true)
            ->exists();
    }

    /** Meja QR sah: terdaftar dan aktif di outlet itu. */
    public static function isActiveTable(string $outletId, string $number): bool
    {
        return DB::table('outlet_tables')
            ->where('outlet_id', $outletId)
            ->where('number', strtoupper($number))
            ->where('is_active', true)
            ->exists();
    }

    /**
     * Gambar QRIS statis milik outlet (publik, dipindai pelanggan; pembayaran dikonfirmasi manual
     * kasir/barista). Gambar lama dihapus setelah diganti. Biaya antar ke meja dihapus atas
     * keputusan owner 11 November 2026 (kolom lama tetap ada, selalu 0).
     *
     * Kode QRIS (`qrisPayload`) dibaca browser admin dari gambar yang sama; bila tidak terbaca,
     * QRIS tetap aktif tetapi pelanggan mengetik nominal sendiri.
     *
     * @return array{qris: bool, autoAmount: bool}
     */
    public function updateOrdering(User $actor, mixed $outletId, array $raw, mixed $qris, AuditContext $context): array
    {
        $outlet = $this->load($actor, $outletId);
        $image = MenuImages::read($qris);
        $remove = CatalogInput::boolean($raw['removeQris'] ?? false);
        $rawPayload = $raw['qrisPayload'] ?? null;
        $payload = Qris::normalize($rawPayload);
        if ($image !== null && $rawPayload !== null && $rawPayload !== '' && $payload === null) {
            throw new AccessException('invalid', 'Gambar ini bukan QRIS yang sah. Unggah gambar QRIS resmi dari bank/penyedia QRIS.');
        }
        $newPath = $image === null ? null : MenuImages::path($actor->company_id, $outlet->brand_id, $image['ext']);
        if ($image !== null) {
            $this->images->upload($newPath, $image['bytes'], $image['contentType']);
        }
        $oldPath = $outlet->qris_image_path;
        $path = $newPath ?? ($remove ? null : $oldPath);
        // Kode ikut gambarnya: gambar baru membawa kodenya sendiri, hapus QRIS menghapus keduanya.
        $newPayload = $path === null ? null : ($newPath !== null ? $payload : $outlet->qris_payload);
        try {
            DB::transaction(function () use ($actor, $outlet, $path, $oldPath, $newPayload, $context) {
                DB::table('outlets')->where('id', $outlet->id)->update(['qris_image_path' => $path, 'qris_payload' => $newPayload, 'updated_at' => DB::raw('now()')]);
                $this->audit->record([
                    'company_id' => $outlet->company_id, 'brand_id' => $outlet->brand_id, 'outlet_id' => $outlet->id, 'actor_id' => $actor->id,
                    'action' => 'outlet.ordering_updated', 'entity_type' => 'outlet', 'entity_id' => $outlet->id,
                    'before' => ['qris' => $oldPath !== null],
                    'after' => ['qris' => $path !== null, 'qrisReplaced' => $path !== $oldPath, 'qrisAutoAmount' => $newPayload !== null],
                ], $context);
            });
        } catch (Throwable $error) {
            if ($newPath !== null) {
                try {
                    $this->images->remove([$newPath]);
                } catch (Throwable) {
                    // Biarkan error asli yang naik.
                }
            }
            throw $error;
        }
        // Menu pelanggan di-cache: ketersediaan QRIS harus langsung terlihat.
        $this->storefront->forgetOutlet($outlet->code, $outlet->brand_id);
        if ($oldPath !== null && $oldPath !== $path) {
            try {
                $this->images->remove([$oldPath]);
            } catch (Throwable) {
                // Gambar yatim tidak mengganggu; pengaturan sudah tersimpan.
            }
        }

        return ['qris' => $path !== null, 'autoAmount' => $newPayload !== null];
    }

    /** Toko sedang menerima pesanan pelanggan (QR, web, kiosk). */
    public static function isOpen(string $outletId): bool
    {
        return (bool) DB::table('outlets')->where('id', $outletId)->value('is_open');
    }

    /**
     * Buka/tutup toko dari kasir: cukup `order.create` (kasir) atau `settings.manage` (admin) di outlet itu.
     *
     * @return array{isOpen: bool}
     */
    public function setOpen(User $actor, mixed $outletId, mixed $isOpen, AuditContext $context): array
    {
        if (! is_bool($isOpen)) {
            throw new AccessException('invalid', 'Status toko tidak valid.');
        }
        $outlet = DB::table('outlets')->where('id', CatalogInput::uuid($outletId))->where('company_id', $actor->company_id)->where('is_active', true)->first(['id', 'company_id', 'brand_id', 'is_open'])
            ?? throw new AccessException('not_found', 'Outlet tidak ditemukan.');
        $scope = AccessScope::outlet($outlet->id);
        if (! $actor->can('order.create', $scope) && ! $actor->can('settings.manage', $scope)) {
            throw AccessException::forbidden();
        }
        if ((bool) $outlet->is_open !== $isOpen) {
            DB::transaction(function () use ($actor, $outlet, $isOpen, $context) {
                DB::table('outlets')->where('id', $outlet->id)->update(['is_open' => $isOpen, 'updated_at' => DB::raw('now()')]);
                $this->audit->record([
                    'company_id' => $outlet->company_id,
                    'brand_id' => $outlet->brand_id,
                    'outlet_id' => $outlet->id,
                    'actor_id' => $actor->id,
                    'action' => $isOpen ? 'outlet.opened' : 'outlet.closed',
                    'entity_type' => 'outlet',
                    'entity_id' => $outlet->id,
                ], $context);
            });
        }

        return ['isOpen' => $isOpen];
    }

    private function load(User $actor, mixed $outletId): object
    {
        $id = CatalogInput::uuid($outletId);
        $outlet = DB::table('outlets')->where('id', $id)->where('company_id', $actor->company_id)->first()
            ?? throw new AccessException('not_found', 'Outlet tidak ditemukan.');
        if (! $this->allowed($actor, $outlet->id)) {
            throw AccessException::forbidden();
        }

        return $outlet;
    }

    private function allowed(User $actor, string $outletId): bool
    {
        return $actor->can('settings.manage', AccessScope::outlet($outletId));
    }
}

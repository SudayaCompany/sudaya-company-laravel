<?php

namespace App\Providers;

use App\Models\User;
use App\Services\Attendance\AttendancePhotos;
use App\Services\Attendance\AttendancePhotoStorage;
use App\Services\Auth\StaffUserProvider;
use App\Services\Catalog\MenuImages;
use App\Services\Catalog\MenuImageStorage;
use App\Services\Inventory\EvidenceStorage;
use App\Services\Push\PushTransport;
use App\Services\Push\WebPushTransport;
use App\Services\Storage\DiskStorage;
use App\Support\Access\AccessScope;
use App\Support\Access\Rbac;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public array $bindings = [
        PushTransport::class => WebPushTransport::class,
    ];

    public function register(): void
    {
        $this->app->bind(MenuImageStorage::class, fn () => new DiskStorage('public', MenuImages::BUCKET));
        $this->app->bind(AttendancePhotoStorage::class, fn () => new DiskStorage('local', AttendancePhotos::BUCKET));
        $this->app->bind(EvidenceStorage::class, fn () => new DiskStorage('local', EvidenceStorage::FOLDER));
    }

    public function boot(): void
    {
        Auth::provider('staff', fn ($app, array $config) => new StaffUserProvider($app['hash'], $config['model']));

        if ($proxies = config('sudaya.trusted_proxies')) {
            TrustProxies::at($proxies);
        }

        // Di production, migrate:fresh/refresh/reset/rollback dan db:wipe ditolak: semuanya
        // menghapus tabel berisi data asli (docs/PANDUAN_SUPERADMIN.md §Jangan).
        DB::prohibitDestructiveCommands($this->app->isProduction());

        foreach (Rbac::codes() as $permission) {
            Gate::define($permission, fn (User $user, ?AccessScope $scope = null) => $user->is_active
                && $user->hasPermission($permission, $scope));
        }
    }
}

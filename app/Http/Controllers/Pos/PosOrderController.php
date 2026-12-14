<?php

namespace App\Http\Controllers\Pos;

use App\Exceptions\AccessException;
use App\Services\Cash\CashSessions;
use App\Services\Orders\OrderEngine;
use App\Support\Access\AccessScope;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class PosOrderController
{
    private const VIEWS = ['pending' => 'unpaid', 'active' => 'active', 'done' => 'completed', 'paid' => 'paid', 'today' => null];

    /** Area tampilan: 'pos' (layout kasir) atau 'admin' (sidebar admin, mis. untuk Owner). */
    protected const AREA = 'pos';

    public function __construct(private OrderEngine $orders) {}

    public function index(Request $request): Response
    {
        [$outlets, $outlet] = PosOutlet::resolve($this->orders, $request, 'order.view');
        $view = array_key_exists((string) $request->query('view'), self::VIEWS) ? (string) $request->query('view') : 'pending';
        $q = is_string($request->query('q')) && trim($request->query('q')) !== '' ? mb_substr(trim($request->query('q')), 0, 60) : null;
        $today = CarbonImmutable::now($outlet['timezone'])->toDateString();
        $date = (string) $request->query('date');
        // Tanggal tidak sah atau di masa depan → kembali ke hari ini.
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 && checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4)) && $date <= $today ? $date : $today;

        return Inertia::render('pos/orders/index', [
            'area' => static::AREA,
            'outlet' => ['id' => $outlet['id'], 'name' => $outlet['name'], 'timezone' => $outlet['timezone']],
            'outlets' => array_map(fn ($o) => ['id' => $o['id'], 'name' => $o['name']], $outlets),
            'view' => $view,
            'q' => $q,
            'date' => $date,
            'today' => $today,
            'list' => $this->orders->list($request->user(), $outlet, ['status' => self::VIEWS[$view], 'q' => $q, 'date' => $date, 'page' => $request->query('page', 1)]),
            'topic' => OrderEngine::outletTopic($outlet['id']),
            // Open bill rapat: tagihan gabungan per ruang. Bayar hanya dari area kasir; dicek ulang di server.
            'meetingBills' => $this->orders->meetingBills($request->user(), $outlet),
            'meetingPay' => static::AREA === 'pos' && $request->user()->can('payment.confirm_cash', AccessScope::outlet($outlet['id'])) ? [
                'cashSessionOpen' => CashSessions::hasOpen($outlet['id']),
                'qris' => DB::table('outlets')->where('id', $outlet['id'])->value('qris_image_path') !== null,
            ] : null,
        ]);
    }

    public function show(Request $request, string $order): Response
    {
        $detail = $this->load($request, $order);
        $user = $request->user();
        $scope = AccessScope::outlet($detail['outletId']);
        // Bayar, batal, dan refund adalah aksi kasir: hanya di area POS. Area admin hanya
        // memantau dan memutuskan persetujuan.
        $cashier = static::AREA === 'pos';

        return Inertia::render('pos/orders/show', [
            'area' => static::AREA,
            'order' => $detail,
            // Hanya untuk menampilkan tombol; setiap aksi diperiksa ulang di server.
            'flags' => [
                'canConfirmCash' => $cashier && $user->can('payment.confirm_cash', $scope),
                'canCancel' => $cashier && $user->can('order.void', $scope),
                'canDecide' => ($user->can('approval.approve', $scope) || $user->can('approval.reject', $scope))
                    && ($detail['pendingApproval']['requestedBy'] ?? null) !== $user->id,
                'canRefund' => $cashier && $user->can('payment.refund', $scope),
                'canOpenCash' => $cashier && $user->can('cash.open', $scope),
                'canCorrectPayment' => ! $cashier && $user->can('approval.approve', $scope)
                    && in_array($detail['paymentStatus'], ['pending', 'expired'], true) && $detail['status'] !== 'refunded',
            ],
            'cashSessionOpen' => CashSessions::hasOpen($detail['outletId']),
            'topic' => OrderEngine::outletTopic($detail['outletId']),
        ]);
    }

    /** Struk 58–80 mm, dicetak lewat dialog print browser (PRD §46). */
    public function receipt(Request $request, string $order): Response
    {
        return Inertia::render('pos/orders/receipt', ['order' => $this->load($request, $order)]);
    }

    private function load(Request $request, string $order): array
    {
        try {
            return $this->orders->detail($request->user(), $order);
        } catch (AccessException) {
            // Order company lain, outlet tanpa izin, atau id tidak valid: 404 tanpa bocor info.
            abort(404);
        }
    }
}

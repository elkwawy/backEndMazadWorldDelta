<?php

namespace App\Http\Controllers;

use App\Models\Auction;
use App\Models\Bid;
use App\Models\Client;
use App\Models\Order;
use App\Models\Seller;
use App\Traits\HttpResponses;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Wave Final (H6): admin analytics overview.
 *
 * Admin-only (constructor: auth:api + the admin gate, same
 * pattern as AdminOrderController). No new tables: every number
 * is aggregated from the existing auctions / bids / orders /
 * clients / sellers tables.
 *
 * The whole payload is cached for 10 minutes
 * (Cache::remember, key 'analytics:overview', file cache - the
 * default store) because the aggregation queries are expensive
 * and the numbers do not need to be live to the second. POST
 * /v1/analytics/refresh forgets the key; the next overview call
 * recomputes it. A stale cache can therefore lag at most 10
 * minutes behind reality - that is the documented trade-off.
 *
 * Definitions (so the numbers are unambiguous):
 *   - auctions_without_winner: 'ended' auctions whose winner_id
 *     is NULL (closed with no winner - including reserve-not-met
 *     closes). Draft/scheduled auctions are not counted here:
 *     they never had a chance to win yet.
 *   - revenue: the SUM of paid orders only (amount = what the
 *     winner paid; commission = the platform's cut recorded on
 *     those orders). Pending/expired orders are not revenue.
 *   - avg_final_price: the average current_price of 'completed'
 *     auctions only (an auction is 'completed' when its order was
 *     paid). 0 when no auction completed yet.
 *   - payment_completion_rate: paid / (paid + expired) as a
 *     percent. Cancelled orders are excluded (an admin cancelled
 *     them - that is not a payment failure). 0 when the
 *     denominator is 0.
 *   - most_active_categories: top 5 categories by auction count.
 *   - new_clients_today: clients created today (any verification
 *     state).
 */
class AnalyticsController extends Controller
{
    use HttpResponses;

    public const CACHE_KEY = 'analytics:overview';

    public const CACHE_TTL_SECONDS = 600;

    public function __construct()
    {
        $this->middleware('auth:api');
        $this->middleware('admin');
    }

    public function overview()
    {
        $data = Cache::remember(self::CACHE_KEY, self::CACHE_TTL_SECONDS, fn () => $this->computeOverview());

        return $this->success($data, 'Analytics overview retrieved successfully');
    }

    public function refresh()
    {
        Cache::forget(self::CACHE_KEY);

        return $this->success(null, 'Analytics cache refreshed');
    }

    private function computeOverview(): array
    {
        $paidOrders = Order::where('status', 'paid')->count();
        $expiredOrders = Order::where('status', 'expired')->count();

        $completionDenominator = $paidOrders + $expiredOrders;

        $mostActiveCategories = Auction::select('category_id', DB::raw('COUNT(*) as auctions_count'))
            ->whereNotNull('category_id')
            ->groupBy('category_id')
            ->orderByDesc('auctions_count')
            ->limit(5)
            ->get()
            ->map(function ($row) {
                $category = \App\Models\Category::find($row->category_id);

                return [
                    'category_id' => (int) $row->category_id,
                    'category_name' => $category ? $category->name : null,
                    'auctions_count' => (int) $row->auctions_count,
                ];
            })
            ->all();

        return [
            'auctions' => [
                'active' => Auction::where('status', 'active')->count(),
                'ended' => Auction::where('status', 'ended')->count(),
                'awaiting_payment' => Auction::where('status', 'awaiting_payment')->count(),
                'completed' => Auction::where('status', 'completed')->count(),
                'draft' => Auction::where('status', 'draft')->count(),
                'scheduled' => Auction::where('status', 'scheduled')->count(),
                'without_winner' => Auction::where('status', 'ended')->whereNull('winner_id')->count(),
            ],
            'bids_today' => Bid::whereDate('created_at', today())->count(),
            'orders' => [
                'pending_payment' => Order::where('status', 'pending_payment')->count(),
                'paid' => $paidOrders,
                'expired' => $expiredOrders,
            ],
            'clients' => [
                'total' => Client::count(),
                'verified' => Client::where('is_verified', true)->count(),
                'new_today' => Client::whereDate('created_at', today())->count(),
            ],
            'sellers' => [
                'pending' => Seller::where('status', 'pending')->count(),
                'approved' => Seller::where('status', 'approved')->count(),
            ],
            'revenue' => [
                'paid_orders_total' => (float) Order::where('status', 'paid')->sum('amount'),
                'commission_total' => (float) Order::where('status', 'paid')->sum('commission_total'),
            ],
            'avg_final_price_completed' => round((float) (Auction::where('status', 'completed')->avg('current_price') ?? 0), 2),
            'payment_completion_rate' => $completionDenominator > 0
                ? round($paidOrders / $completionDenominator * 100, 2)
                : 0,
            'most_active_categories' => $mostActiveCategories,
        ];
    }
}

<?php

namespace App\Http\Controllers;

use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Section-wise reports for the admin dashboard.
 *
 * Every endpoint is admin only and returns:
 *  - totals     : all-time figures for the section
 *  - periods    : today / yesterday / this_week / last_week / this_month / last_month
 *  - trend      : a chart series grouped by ?group=day (last 30 days), week (last 12 weeks)
 *                 or month (last 12 months)
 */
class AdminDashboardReportController extends Controller
{
    /** Order statuses that never turn into revenue. */
    private const VOID_ORDER_STATUSES = ['cancelled', 'canceled', 'failed', 'returned', 'refunded', 'rejected'];

    /** Payment statuses that mean the money was received. */
    private const PAID_STATUSES = ['paid', 'success', 'completed'];

    private const CUSTOMER_TYPES = ['customer', 'user'];

    // ------------------------------------------------------------------
    // Endpoints
    // ------------------------------------------------------------------

    /** GET /api/reports/admin/orders */
    public function orders(Request $request): JsonResponse
    {
        return $this->respond($request, function (string $group) {
            $orders = fn () => DB::table('orders');
            $valid = fn () => $this->whereNotVoid(DB::table('orders'));

            $totalCount = (int) $orders()->count();
            $totalAmount = (float) $orders()->sum('total');
            $validCount = (int) $valid()->count();
            $netAmount = (float) $valid()->sum('total');
            $paidAmount = (float) $this->whereLowerIn($valid(), 'payment_status', self::PAID_STATUSES)->sum('total');

            $periods = $this->periods(function (Carbon $from, Carbon $to) use ($valid, $orders) {
                return [
                    'count' => (int) $orders()->whereBetween('created_at', [$from, $to])->count(),
                    'amount' => (float) $valid()->whereBetween('created_at', [$from, $to])->sum('total'),
                ];
            });

            $data = [
                'totals' => [
                    'orders_count' => $totalCount,
                    'valid_orders_count' => $validCount,
                    'void_orders_count' => $totalCount - $validCount,
                    'gross_amount' => round($totalAmount, 2),
                    'net_amount' => round($netAmount, 2),
                    'paid_amount' => round($paidAmount, 2),
                    'unpaid_amount' => round(max($netAmount - $paidAmount, 0), 2),
                    'average_order_value' => $validCount ? round($netAmount / $validCount, 2) : 0,
                ],
                'periods' => $periods,
                'by_status' => $this->breakdown('orders', 'status', 'total'),
                // Status shows each status's own amount (so cancelled value is visible);
                // payment breakdowns follow the net amount and leave void orders' money out.
                'by_payment_status' => $this->breakdown('orders', 'payment_status', $this->validAmountExpression('total')),
                'by_payment_method' => Schema::hasColumn('orders', 'payment_method')
                    ? $this->breakdown('orders', 'payment_method', $this->validAmountExpression('total'))
                    : [],
                'by_order_type' => Schema::hasColumn('orders', 'order_type')
                    ? $this->breakdown('orders', 'order_type', 'total')
                    : [],
                // Like the period cards: count every order, sum only non-void ones.
                'trend' => $this->trend(
                    $group,
                    fn () => DB::table('orders'),
                    'created_at',
                    $this->validAmountExpression('total')
                ),
                'recent' => DB::table('orders')
                    ->select('id', 'order_number', 'customer_name', 'customer_phone', 'total', 'status', 'payment_status', 'created_at')
                    ->orderByDesc('id')
                    ->limit(10)
                    ->get(),
                'notes' => [
                    'net_amount' => 'Order totals excluding ' . implode(', ', self::VOID_ORDER_STATUSES) . ' orders.',
                    'paid_amount' => 'Net amount of orders whose payment status is ' . implode(', ', self::PAID_STATUSES) . '.',
                ],
            ];

            return ['Order report fetched', $data];
        });
    }

    /** GET /api/reports/admin/shops */
    public function shops(Request $request): JsonResponse
    {
        return $this->respond($request, function (string $group) {
            $shops = fn () => DB::table('shops');

            $withActiveSubscription = Schema::hasTable('store_subscriptions')
                ? (int) DB::table('store_subscriptions')
                    ->where('status', 'active')
                    ->distinct()
                    ->count('store_id')
                : 0;

            $data = [
                'totals' => [
                    'shops_count' => (int) $shops()->count(),
                    'active_count' => (int) $this->whereLowerIn($shops(), 'status', ['active', 'approved'])->count(),
                    'pending_count' => (int) $this->whereLowerIn($shops(), 'status', ['pending'])->count(),
                    'with_active_subscription' => $withActiveSubscription,
                ],
                'periods' => $this->periods(fn (Carbon $from, Carbon $to) => [
                    'count' => (int) $shops()->whereBetween('created_at', [$from, $to])->count(),
                ]),
                'by_status' => $this->breakdown('shops', 'status'),
                'trend' => $this->trend($group, fn () => DB::table('shops'), 'created_at'),
                'recent' => DB::table('shops')
                    ->select('id', 'name', 'shop_name', 'slug', 'logo', 'status', 'created_at')
                    ->orderByDesc('id')
                    ->limit(10)
                    ->get(),
            ];

            return ['Shop onboarding report fetched', $data];
        });
    }

    /** GET /api/reports/admin/customers */
    public function customers(Request $request): JsonResponse
    {
        return $this->respond($request, function (string $group) {
            $customers = fn () => $this->whereLowerIn(DB::table('users'), 'user_type', self::CUSTOMER_TYPES);

            $withOrders = (int) DB::table('orders')
                ->join('users', 'users.id', '=', 'orders.user_id')
                ->whereIn(DB::raw('LOWER(users.user_type)'), self::CUSTOMER_TYPES)
                ->distinct()
                ->count('orders.user_id');

            $total = (int) $customers()->count();

            $data = [
                'totals' => [
                    'customers_count' => $total,
                    'customers_with_orders' => $withOrders,
                    'customers_without_orders' => max($total - $withOrders, 0),
                ],
                'periods' => $this->periods(fn (Carbon $from, Carbon $to) => [
                    'count' => (int) $customers()->whereBetween('created_at', [$from, $to])->count(),
                ]),
                'trend' => $this->trend(
                    $group,
                    fn () => DB::table('users'),
                    'created_at',
                    null,
                    fn ($query) => $this->whereLowerIn($query, 'user_type', self::CUSTOMER_TYPES)
                ),
            ];

            return ['Customer report fetched', $data];
        });
    }

    /** GET /api/reports/admin/subscriptions */
    public function subscriptions(Request $request): JsonResponse
    {
        return $this->respond($request, function (string $group) {
            if (!Schema::hasTable('store_subscriptions')) {
                return ['Subscription report fetched', null];
            }

            $subs = fn () => DB::table('store_subscriptions');
            $hasPayments = Schema::hasTable('online_payments') && Schema::hasColumn('online_payments', 'payment_type');

            // Money received through the payment gateway for subscriptions.
            $gatewayPayments = fn () => $this->whereLowerIn(
                DB::table('online_payments')->where('payment_type', 'store_subscription'),
                'status',
                ['success', 'completed']
            );
            // Paid subscriptions an admin sold or assigned by hand (no gateway payment).
            $manualSales = fn () => DB::table('store_subscriptions')
                ->where('payment_status', 'paid')
                ->where('payment_reference', 'like', 'ADMIN_ASSIGNED%')
                ->where('price', '>', 0);

            $paidAt = DB::raw('COALESCE(paid_at, created_at)');
            $gatewayIncome = $hasPayments ? (float) $gatewayPayments()->sum('amount') : 0.0;
            $manualIncome = (float) $manualSales()->sum('price');

            $attempts = $hasPayments ? [
                'total' => (int) DB::table('online_payments')->where('payment_type', 'store_subscription')->count(),
                'success' => (int) $gatewayPayments()->count(),
                'failed' => (int) $this->whereLowerIn(
                    DB::table('online_payments')->where('payment_type', 'store_subscription'),
                    'status',
                    ['failed', 'cancelled']
                )->count(),
            ] : ['total' => 0, 'success' => 0, 'failed' => 0];
            $attempts['pending'] = max($attempts['total'] - $attempts['success'] - $attempts['failed'], 0);
            $attempts['success_rate'] = $attempts['total']
                ? round($attempts['success'] / $attempts['total'] * 100, 1)
                : 0;

            $byPackage = DB::table('store_subscriptions')
                ->leftJoin('subscription_packages', 'subscription_packages.id', '=', 'store_subscriptions.subscription_package_id')
                ->selectRaw('store_subscriptions.subscription_package_id as package_id')
                ->selectRaw('MAX(subscription_packages.name) as package_name')
                ->selectRaw('COUNT(*) as subscriptions_count')
                ->selectRaw("SUM(CASE WHEN store_subscriptions.status = 'active' THEN 1 ELSE 0 END) as active_count")
                ->selectRaw("SUM(CASE WHEN store_subscriptions.payment_status = 'paid' THEN store_subscriptions.price ELSE 0 END) as paid_value")
                ->groupBy('store_subscriptions.subscription_package_id')
                ->orderByDesc('subscriptions_count')
                ->get()
                ->map(fn ($row) => [
                    'package_id' => $row->package_id,
                    'package_name' => $row->package_name ?: 'Package #' . $row->package_id,
                    'subscriptions_count' => (int) $row->subscriptions_count,
                    'active_count' => (int) $row->active_count,
                    'paid_value' => round((float) $row->paid_value, 2),
                ])
                ->values();

            $data = [
                'totals' => [
                    'subscriptions_count' => (int) $subs()->count(),
                    'active_count' => (int) $subs()->where('status', 'active')->count(),
                    'pending_count' => (int) $subs()->where('status', 'pending')->count(),
                    'expired_count' => (int) $subs()->where('status', 'expired')->count(),
                    'cancelled_count' => (int) $subs()->where('status', 'cancelled')->count(),
                    'paid_count' => (int) $subs()->where('payment_status', 'paid')->count(),
                ],
                'income' => [
                    'gateway_income' => round($gatewayIncome, 2),
                    'manual_income' => round($manualIncome, 2),
                    'total_income' => round($gatewayIncome + $manualIncome, 2),
                    'periods' => $this->periods(function (Carbon $from, Carbon $to) use ($hasPayments, $gatewayPayments, $manualSales, $paidAt) {
                        $gateway = $hasPayments
                            ? (float) $gatewayPayments()->whereBetween($paidAt, [$from, $to])->sum('amount')
                            : 0.0;
                        $manual = (float) $manualSales()->whereBetween('created_at', [$from, $to])->sum('price');

                        return ['amount' => round($gateway + $manual, 2), 'gateway' => round($gateway, 2), 'manual' => round($manual, 2)];
                    }),
                ],
                'payment_attempts' => $attempts,
                'periods' => $this->periods(fn (Carbon $from, Carbon $to) => [
                    'count' => (int) $subs()->whereBetween('created_at', [$from, $to])->count(),
                ]),
                'by_status' => $this->breakdown('store_subscriptions', 'status'),
                'by_package' => $byPackage,
                'trend' => $this->mergeTrends(
                    $this->trend($group, fn () => DB::table('store_subscriptions'), 'created_at'),
                    $hasPayments
                        ? $this->trend($group, fn () => $gatewayPayments(), 'COALESCE(paid_at, created_at)', 'amount')
                        : [],
                    $this->trend($group, fn () => $manualSales(), 'created_at', 'price')
                ),
                'notes' => [
                    'gateway_income' => 'Successful subscription payments received through the payment gateway.',
                    'manual_income' => 'Paid subscriptions sold or assigned by an admin outside the gateway.',
                ],
            ];

            return ['Subscription report fetched', $data];
        });
    }

    /** GET /api/reports/admin/top-shops?period=all|today|week|month|year&limit=10 */
    public function topShops(Request $request): JsonResponse
    {
        return $this->respond($request, function () use ($request) {
            $limit = min(max((int) $request->query('limit', 10), 1), 50);
            $period = (string) $request->query('period', 'all');

            $query = DB::table('order_items')
                ->join('orders', 'orders.id', '=', 'order_items.order_id')
                ->join('shops', 'shops.id', '=', 'order_items.shop_id');
            $this->whereNotVoid($query, 'orders.status');

            [$from, $to] = $this->periodRange($period);
            if ($from) {
                $query->whereBetween('orders.created_at', [$from, $to]);
            }

            $rows = $query
                ->selectRaw('order_items.shop_id as shop_id')
                ->selectRaw('MAX(shops.name) as name')
                ->selectRaw('MAX(shops.shop_name) as shop_name')
                ->selectRaw('MAX(shops.slug) as slug')
                ->selectRaw('MAX(shops.logo) as logo')
                ->selectRaw('MAX(shops.status) as status')
                ->selectRaw('COUNT(DISTINCT order_items.order_id) as orders_count')
                ->selectRaw('COALESCE(SUM(order_items.qty), 0) as items_sold')
                ->selectRaw('COALESCE(SUM(order_items.line_total), 0) as revenue')
                ->groupBy('order_items.shop_id')
                ->orderByDesc('revenue')
                ->limit($limit)
                ->get();

            $packages = [];
            if ($rows->isNotEmpty() && Schema::hasTable('store_subscriptions')) {
                $packages = DB::table('store_subscriptions')
                    ->leftJoin('subscription_packages', 'subscription_packages.id', '=', 'store_subscriptions.subscription_package_id')
                    ->whereIn('store_subscriptions.store_id', $rows->pluck('shop_id'))
                    ->where('store_subscriptions.status', 'active')
                    ->orderByDesc('store_subscriptions.id')
                    ->get(['store_subscriptions.store_id', 'subscription_packages.name'])
                    ->unique('store_id')
                    ->pluck('name', 'store_id')
                    ->all();
            }

            $data = [
                'period' => $period,
                'shops' => $rows->values()->map(fn ($row, $index) => [
                    'rank' => $index + 1,
                    'shop_id' => (int) $row->shop_id,
                    'name' => $row->name ?: ($row->shop_name ?: 'Shop #' . $row->shop_id),
                    'slug' => $row->slug,
                    'logo' => $row->logo,
                    'status' => $row->status,
                    'orders_count' => (int) $row->orders_count,
                    'items_sold' => (int) $row->items_sold,
                    'revenue' => round((float) $row->revenue, 2),
                    'average_order_value' => $row->orders_count ? round((float) $row->revenue / (int) $row->orders_count, 2) : 0,
                    'package' => $packages[$row->shop_id] ?? null,
                ]),
            ];

            return ['Top shops fetched', $data];
        });
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * Admin guard + error handling shared by every endpoint.
     * $build receives the chart grouping and returns [message, data].
     */
    private function respond(Request $request, callable $build): JsonResponse
    {
        $user = $request->attributes->get('api_user');
        $isAdmin = in_array('admin', [
            strtolower((string) ($user?->user_type ?? '')),
            strtolower((string) ($user?->role ?? '')),
        ], true);

        if (!$isAdmin) {
            return response()->json(['status' => 'failed', 'message' => 'Only admin can view dashboard reports', 'errors' => null], 403);
        }

        $group = strtolower((string) $request->query('group', 'day'));
        if (!in_array($group, ['day', 'week', 'month'], true)) {
            $group = 'day';
        }

        try {
            [$message, $data] = $build($group);

            return response()->json([
                'status' => 'success',
                'message' => $message,
                'data' => $data,
                'meta' => ['group' => $group, 'generated_at' => Carbon::now()->toIso8601String(), 'timezone' => config('app.timezone')],
            ]);
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['status' => 'failed', 'message' => 'Something went wrong', 'errors' => ['error' => $e->getMessage()]], 500);
        }
    }

    /** Counts (and optional sums) for the six comparison periods. */
    private function periods(callable $measure): array
    {
        $now = Carbon::now();
        $ranges = [
            'today' => [$now->copy()->startOfDay(), $now->copy()->endOfDay()],
            'yesterday' => [$now->copy()->subDay()->startOfDay(), $now->copy()->subDay()->endOfDay()],
            'this_week' => [$now->copy()->startOfWeek(), $now->copy()->endOfDay()],
            'last_week' => [$now->copy()->subWeek()->startOfWeek(), $now->copy()->subWeek()->endOfWeek()],
            'this_month' => [$now->copy()->startOfMonth(), $now->copy()->endOfDay()],
            'last_month' => [$now->copy()->subMonthNoOverflow()->startOfMonth(), $now->copy()->subMonthNoOverflow()->endOfMonth()],
        ];

        $result = [];
        foreach ($ranges as $key => [$from, $to]) {
            $result[$key] = $measure($from, $to) + [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
            ];
        }

        return $result;
    }

    /** [from, to] for the top-shops period filter; [null, null] means all time. */
    private function periodRange(string $period): array
    {
        $now = Carbon::now();

        return match ($period) {
            'today' => [$now->copy()->startOfDay(), $now->copy()->endOfDay()],
            'week' => [$now->copy()->startOfWeek(), $now->copy()->endOfDay()],
            'month' => [$now->copy()->startOfMonth(), $now->copy()->endOfDay()],
            'year' => [$now->copy()->startOfYear(), $now->copy()->endOfDay()],
            default => [null, null],
        };
    }

    /**
     * Chart series. Grouping by DATE() in SQL works on MySQL and SQLite;
     * days are then folded into weeks or months here so every bucket is present,
     * even when nothing happened that day.
     */
    private function trend(string $group, callable $baseQuery, string $dateExpression, ?string $sumColumn = null, ?callable $scope = null): array
    {
        $buckets = $this->buckets($group);
        if (!$buckets) {
            return [];
        }

        $first = Carbon::parse($buckets[0]['start'])->startOfDay();
        $query = $baseQuery();
        if ($scope) {
            $scope($query);
        }

        $select = "DATE({$dateExpression}) as day, COUNT(*) as aggregate_count";
        if ($sumColumn) {
            $select .= ", COALESCE(SUM({$sumColumn}), 0) as aggregate_sum";
        }

        $rows = $query
            ->where(DB::raw($dateExpression), '>=', $first)
            ->selectRaw($select)
            ->groupBy(DB::raw("DATE({$dateExpression})"))
            ->get();

        $index = [];
        foreach ($buckets as $i => $bucket) {
            $index[$bucket['key']] = $i;
            $buckets[$i]['count'] = 0;
            if ($sumColumn) {
                $buckets[$i]['amount'] = 0.0;
            }
        }

        foreach ($rows as $row) {
            $key = $this->bucketKey($group, Carbon::parse($row->day));
            if (!isset($index[$key])) {
                continue;
            }
            $buckets[$index[$key]]['count'] += (int) $row->aggregate_count;
            if ($sumColumn) {
                $buckets[$index[$key]]['amount'] = round($buckets[$index[$key]]['amount'] + (float) $row->aggregate_sum, 2);
            }
        }

        return $buckets;
    }

    /** Subscription trend: new subscriptions plus gateway and manual income per bucket. */
    private function mergeTrends(array $subscriptions, array $gateway, array $manual): array
    {
        foreach ($subscriptions as $i => $bucket) {
            $gatewayAmount = (float) ($gateway[$i]['amount'] ?? 0);
            $manualAmount = (float) ($manual[$i]['amount'] ?? 0);
            $subscriptions[$i]['paid_count'] = (int) ($gateway[$i]['count'] ?? 0) + (int) ($manual[$i]['count'] ?? 0);
            $subscriptions[$i]['gateway_income'] = round($gatewayAmount, 2);
            $subscriptions[$i]['manual_income'] = round($manualAmount, 2);
            $subscriptions[$i]['amount'] = round($gatewayAmount + $manualAmount, 2);
        }

        return $subscriptions;
    }

    private function buckets(string $group): array
    {
        $now = Carbon::now();
        $buckets = [];

        if ($group === 'month') {
            for ($i = 11; $i >= 0; $i--) {
                $start = $now->copy()->startOfMonth()->subMonthsNoOverflow($i);
                $buckets[] = [
                    'key' => $start->format('Y-m'),
                    'label' => $start->format('M Y'),
                    'start' => $start->toDateString(),
                    'end' => $start->copy()->endOfMonth()->toDateString(),
                ];
            }

            return $buckets;
        }

        if ($group === 'week') {
            for ($i = 11; $i >= 0; $i--) {
                $start = $now->copy()->startOfWeek()->subWeeks($i);
                $buckets[] = [
                    'key' => $start->toDateString(),
                    'label' => $start->format('d M'),
                    'start' => $start->toDateString(),
                    'end' => $start->copy()->endOfWeek()->toDateString(),
                ];
            }

            return $buckets;
        }

        foreach (CarbonPeriod::create($now->copy()->subDays(29)->startOfDay(), $now->copy()->startOfDay()) as $day) {
            $buckets[] = [
                'key' => $day->toDateString(),
                'label' => $day->format('d M'),
                'start' => $day->toDateString(),
                'end' => $day->toDateString(),
            ];
        }

        return $buckets;
    }

    private function bucketKey(string $group, Carbon $day): string
    {
        return match ($group) {
            'month' => $day->format('Y-m'),
            'week' => $day->copy()->startOfWeek()->toDateString(),
            default => $day->toDateString(),
        };
    }

    /** Count (and optional sum) per value of a column, normalised to lower case. */
    private function breakdown(string $table, string $column, ?string $sumColumn = null): array
    {
        $select = "LOWER(COALESCE({$column}, 'unknown')) as value, COUNT(*) as aggregate_count";
        if ($sumColumn) {
            $select .= ", COALESCE(SUM({$sumColumn}), 0) as aggregate_sum";
        }

        return DB::table($table)
            ->selectRaw($select)
            ->groupBy(DB::raw("LOWER(COALESCE({$column}, 'unknown'))"))
            ->orderByDesc('aggregate_count')
            ->get()
            ->map(function ($row) use ($sumColumn) {
                $item = ['value' => (string) $row->value, 'count' => (int) $row->aggregate_count];
                if ($sumColumn) {
                    $item['amount'] = round((float) $row->aggregate_sum, 2);
                }

                return $item;
            })
            ->values()
            ->all();
    }

    private function whereLowerIn($query, string $column, array $values)
    {
        return $query->whereIn(DB::raw("LOWER({$column})"), $values);
    }

    /** SQL that yields the column for non-void orders and 0 otherwise (statuses are constants, not input). */
    private function validAmountExpression(string $column, string $statusColumn = 'status'): string
    {
        $void = "'" . implode("', '", self::VOID_ORDER_STATUSES) . "'";

        return "CASE WHEN {$statusColumn} IS NULL OR LOWER({$statusColumn}) NOT IN ({$void}) THEN {$column} ELSE 0 END";
    }

    /** Orders that are not cancelled/failed/returned (a NULL status counts as valid). */
    private function whereNotVoid($query, string $column = 'status')
    {
        return $query->where(function ($q) use ($column) {
            $q->whereNull($column)->orWhereNotIn(DB::raw("LOWER({$column})"), self::VOID_ORDER_STATUSES);
        });
    }
}

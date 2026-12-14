<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Carbon;

class StatsController extends Controller
{
    public function getDashboardStats(Request $request)
    {
        try {
            $period = $request->get('period', 'today');
            $status = 5; // حالة الطلب "مكتمل"
            $tz = 'Africa/Algiers';

            // 1. تحديد النطاق الزمني
            if ($period == 'yesterday') {
                $from = Carbon::yesterday($tz)->startOfDay();
                $to = Carbon::yesterday($tz)->endOfDay();
            } elseif ($period == 'week') {
                $from = Carbon::now($tz)->startOfWeek(Carbon::SATURDAY);
                $to = Carbon::now($tz)->endOfWeek(Carbon::FRIDAY);
            } elseif ($period == 'month') {
                $from = Carbon::now($tz)->startOfMonth();
                $to = Carbon::now($tz)->endOfMonth();
            } else {
                $from = Carbon::today($tz)->startOfDay();
                $to = Carbon::today($tz)->endOfDay();
            }

            // 2. إحصائيات الفترة الحالية
            $stats = $this->calculateStats($from, $to, $status);

            // 3. تحليل الأشهر الستة الأخيرة + المتوسط الشهري
            $monthlyTrend = [];
            for ($i = 5; $i >= 0; $i--) {
                $mStart = Carbon::now($tz)->subMonths($i)->startOfMonth();
                $mEnd = Carbon::now($tz)->subMonths($i)->endOfMonth();
                $mStats = $this->calculateStats($mStart, $mEnd, $status);
                
                // حساب المتوسط لهذا الشهر
                $monthlyAvg = $mStats['count'] > 0 ? ($mStats['profit'] / $mStats['count']) : 0;

                $monthlyTrend[] = [
                    'month_name' => $mStart->translatedFormat('M'),
                    'profit' => round($mStats['profit'], 2),
                    'orders' => $mStats['count'],
                    'monthly_avg' => round($monthlyAvg, 2) // العمود الثالث المطلوب بالدينار
                ];
            }

            // 4. السجل اليومي (آخر 30 يوم) مع معالجة الطلبات بدون موزع
            $dailyBreakdown = DB::table('orders')
                ->where('order_status_id', $status)
                ->select(DB::raw('DATE(created_at) as order_day'))
                ->groupBy('order_day')
                ->orderBy('order_day', 'desc')
                ->limit(30)
                ->get()
                ->map(function($day) use ($status, $tz) {
                    $dStart = Carbon::parse($day->order_day, $tz)->startOfDay();
                    $dEnd = Carbon::parse($day->order_day, $tz)->endOfDay();
                    $dStats = $this->calculateStats($dStart, $dEnd, $status);
                    
                    // جلب الموزعين + احتساب الطلبات بدون موزع (Left Join)
                    $drivers = DB::table('orders as o')
                        ->leftJoin('users as u', 'u.id', '=', 'o.driver_id')
                        ->where('o.order_status_id', $status)
                        ->whereBetween('o.created_at', [$dStart, $dEnd])
                        ->select(
                            DB::raw('IFNULL(u.name, "استلام من المحل / بدون موزع") as name'), 
                            DB::raw('count(o.id) as orders_count')
                        )
                        ->groupBy('o.driver_id', 'u.name')
                        ->get();

                    return [
                        'order_day' => $day->order_day,
                        'profit_total' => round($dStats['profit'], 2),
                        'orders_count' => $dStats['count'],
                        'avg_profit_per_order' => $dStats['count'] > 0 ? round($dStats['profit'] / $dStats['count'], 1) : 0,
                        'drivers' => $drivers
                    ];
                });

            // 5. طلبات اليوم: تفاصيل كاملة (المطعم، الزبون، السائق، الأوقات، مدة التأخير، البنود)
            $todayRaw = DB::table('orders as o')
                ->leftJoin('users as u', 'u.id', '=', 'o.user_id')
                ->leftJoin('users as d', 'd.id', '=', 'o.driver_id')
                ->leftJoin('order_statuses as os', 'os.id', '=', 'o.order_status_id')
                ->leftJoin('delivery_addresses as da', 'da.id', '=', 'o.delivery_address_id')
                ->whereBetween('o.created_at', [Carbon::today($tz)->startOfDay(), Carbon::today($tz)->endOfDay()])
                ->orderBy('o.id', 'desc')
                ->select(
                    'o.id as order_id',
                    'o.order_status_id',
                    'os.status as status_name',
                    'u.name as customer_name',
                    'u.phone as customer_phone',
                    'd.name as driver_name',
                    'd.phone as driver_phone',
                    'o.created_at',
                    'o.updated_at',
                    'o.taken_at',
                    'o.delivered_at',
                    'o.confirmed_at',
                    DB::raw("(SELECT m.name FROM product_orders po
                              JOIN products p ON p.id = po.product_id
                              JOIN markets m ON m.id = p.market_id
                              WHERE po.order_id = o.id LIMIT 1) as market_name"),
                    DB::raw("(SELECT COALESCE(NULLIF(m.phone,''), NULLIF(m.mobile,'')) FROM product_orders po
                              JOIN products p ON p.id = po.product_id
                              JOIN markets m ON m.id = p.market_id
                              WHERE po.order_id = o.id LIMIT 1) as market_phone")
                )
                ->limit(300)
                ->get();

            // بنود كل طلب (اسم المنتج، الكمية، السعر) + مجموع المنتجات
            $itemsByOrder = [];
            $orderIds = $todayRaw->pluck('order_id')->all();
            if (!empty($orderIds)) {
                $itemRows = DB::table('product_orders as po')
                    ->leftJoin('products as p', 'p.id', '=', 'po.product_id')
                    ->whereIn('po.order_id', $orderIds)
                    ->select('po.order_id', 'p.name as product_name', 'po.price', 'po.quantity')
                    ->get();
                foreach ($itemRows as $ir) {
                    $itemsByOrder[$ir->order_id][] = [
                        'name'  => $ir->product_name,
                        'qty'   => (int) $ir->quantity,
                        'price' => (float) $ir->price,
                    ];
                }
            }

            // تاريخ تغييرات الحالة (وقت الإنشاء الحقيقي + وقت التأكيد الحقيقي)
            $histByOrder = [];
            if (!empty($orderIds)) {
                $histRows = DB::table('order_status_history')
                    ->whereIn('order_id', $orderIds)
                    ->orderBy('changed_at')
                    ->get();
                foreach ($histRows as $h) {
                    $histByOrder[$h->order_id][] = [
                        'old' => $h->old_status,
                        'new' => (int) $h->new_status,
                        'at'  => (int) $h->changed_at,
                    ];
                }
            }

            // القائمة السوداء لأرقام الزبائن (آخر 9 أرقام)
            $blacklistKeys = [];
            try {
                if (\Illuminate\Support\Facades\Schema::hasTable('customer_blacklist')) {
                    $blacklistKeys = DB::table('customer_blacklist')->pluck('phone_key')->all();
                }
            } catch (\Throwable $e) {
                $blacklistKeys = [];
            }

            $phoneKey = function ($phone) {
                $d = preg_replace('/[^0-9]/', '', (string) $phone);
                if (strlen($d) > 9 && substr($d, 0, 3) === '213') {
                    $d = substr($d, 3);
                }
                while (strlen($d) > 9 && $d[0] === '0') {
                    $d = substr($d, 1);
                }
                if (strlen($d) > 9) {
                    $d = substr($d, -9);
                }
                return $d;
            };

            $todayOrders = $todayRaw->map(function ($o) use ($tz, $itemsByOrder, $histByOrder, $blacklistKeys, $phoneKey) {
                    $created = Carbon::parse($o->created_at, $tz);
                    $confirmed = $o->updated_at ? Carbon::parse($o->updated_at, $tz) : null;
                    $taken = $o->taken_at ? Carbon::createFromTimestamp((int) $o->taken_at, $tz) : null;
                    $delivered = $o->delivered_at ? Carbon::createFromTimestamp((int) $o->delivered_at, $tz) : null;

                    // مدة التأخير بالدقائق: من الطلب حتى التوصيل (أو حتى الآن إن لم يُوصَّل)
                    if ($delivered) {
                        $delayMin = (int) $created->diffInMinutes($delivered);
                    } else {
                        $delayMin = (int) $created->diffInMinutes(Carbon::now($tz));
                    }

                    $items = $itemsByOrder[$o->order_id] ?? [];
                    $itemsTotal = 0.0;
                    foreach ($items as $it) {
                        $itemsTotal += ((float) $it['price']) * ((int) $it['qty']);
                    }

                    // وقت الإنشاء والتأكيد الحقيقيان من سجل الحالات
                    $createdEpoch = null;
                    $confirmedEpoch = null;
                    foreach (($histByOrder[$o->order_id] ?? []) as $h) {
                        if ($h['old'] === null && $createdEpoch === null) {
                            $createdEpoch = $h['at'];
                        }
                        if ($confirmedEpoch === null && in_array($h['new'], [2, 3, 4, 5], true)) {
                            $confirmedEpoch = $h['at'];
                        }
                    }
                    if ($confirmedEpoch === null && !empty($o->confirmed_at)) {
                        $confirmedEpoch = (int) $o->confirmed_at;
                    }
                    $confirmedReal = $confirmedEpoch ? Carbon::createFromTimestamp($confirmedEpoch, $tz) : null;
                    $confirmMin = ($confirmedEpoch && $createdEpoch)
                        ? (int) round(($confirmedEpoch - $createdEpoch) / 60)
                        : null;

                    // انتظار الحجز: يتوقف عند حجز الموزع أو التوصيل
                    $takenEpoch = $o->taken_at ? (int) $o->taken_at : null;
                    $deliveredEpoch = $o->delivered_at ? (int) $o->delivered_at : null;
                    $waitRef = $takenEpoch ? $takenEpoch : ($deliveredEpoch ? $deliveredEpoch : time());
                    $waitMin = (int) round(($waitRef - $created->timestamp) / 60);
                    if ($waitMin < 0) {
                        $waitMin = 0;
                    }

                    $custKey = $phoneKey($o->customer_phone);
                    $sid = (int) $o->order_status_id;
                    $isConfirmed = in_array($sid, [2, 3, 4, 5], true) ? 1 : 0;

                    return [
                        'order_id'      => $o->order_id,
                        'market_name'   => $o->market_name,
                        'market_phone'  => $o->market_phone,
                        'customer_name' => $o->customer_name,
                        'customer_phone'=> $o->customer_phone,
                        'customer_phone_key' => $custKey,
                        'customer_blacklisted' => ($custKey !== '' && in_array($custKey, $blacklistKeys, true)) ? 1 : 0,
                        'driver_name'   => $o->driver_name,
                        'driver_phone'  => $o->driver_phone,
                        'status_id'     => (int) $o->order_status_id,
                        'status_name'   => $o->status_name,
                        'ordered_at'    => $created->format('H:i'),
                        'confirmed_at'  => $confirmedReal ? $confirmedReal->format('H:i') : null,
                        'confirm_min'   => $confirmMin,
                        'taken_at'      => $taken ? $taken->format('H:i') : null,
                        'delivered_at'  => $delivered ? $delivered->format('H:i') : null,
                        'delay_min'     => $delayMin,
                        'wait_min'      => $waitMin,
                        'is_late_booking' => $waitMin > 20 ? 1 : 0,
                        'is_delivered'  => $delivered ? 1 : 0,
                        'is_confirmed'  => $isConfirmed,
                        'is_unbooked'   => (!$taken && !$delivered && $isConfirmed && !in_array($sid, [6, 7], true)) ? 1 : 0,
                        'order_date'    => $created->format('Y-m-d'),
                        'items'         => $items,
                        'items_total'   => round($itemsTotal, 2),
                    ];
                });

            return response()->json([
                'success' => true,
                'data' => [
                    'period_profit' => round($stats['profit'], 2),
                    'period_avg' => $stats['count'] > 0 ? round($stats['profit'] / $stats['count'], 2) : 0,
                    'monthly_trend' => $monthlyTrend,
                    'daily_breakdown' => $dailyBreakdown,
                    'today_orders' => $todayOrders,
                    'blacklist' => array_values($blacklistKeys)
                ]
            ]);

        } catch (\Exception $e) {
            return response()->json(['success' => false, 'error' => $e->getMessage()], 500);
        }
    }

    private function calculateStats($from, $to, $status) {
        $ordersQuery = DB::table('orders')
            ->where('order_status_id', $status)
            ->whereBetween('created_at', [$from, $to]);

        $count = $ordersQuery->count();
        $serviceFeesAndFixed = $ordersQuery->sum(DB::raw('service_fee + 30'));

        $commissions = DB::table('product_orders as po')
            ->join('orders as o', 'o.id', '=', 'po.order_id')
            ->join('products as p', 'p.id', '=', 'po.product_id')
            ->join('markets as m', 'm.id', '=', 'p.market_id')
            ->where('o.order_status_id', $status)
            ->whereBetween('o.created_at', [$from, $to])
            ->select(DB::raw('SUM(po.price * po.quantity * m.admin_commission / 100) as total_admin_percent'))
            ->first()->total_admin_percent ?? 0;

        return [
            'profit' => (float)$commissions + (float)$serviceFeesAndFixed, 
            'count' => $count
        ];
    }
    
    public function getMarketsDebts(Request $request)
{
    try {
        $status = 5; // حالة "تم التسليم" فقط كما في الإكسيل
        $tz = 'Africa/Algiers';

        $markets = \App\Models\Market::select('id', 'name', 'admin_commission')
            ->get()
            ->map(function ($market) use ($status, $tz) {
                
                // 1. حساب العمولات المستحقة فقط للطلبات المكتملة وغير المسواة
                // (نفس منطق لوحة التحكم: Export Admin Commissions — admin_commission_paid = 0)
                $marketData = \DB::table('product_orders as po')
                    ->join('orders as o', 'o.id', '=', 'po.order_id')
                    ->join('products as p', 'p.id', '=', 'po.product_id')
                    ->where('p.market_id', $market->id)
                    ->where('o.order_status_id', $status) // التصفية حسب الحالة 5
                    ->where('o.admin_commission_paid', 0) // فقط الطلبات غير المسواة
                    ->select(
                        \DB::raw('COALESCE(SUM(po.price * po.quantity), 0) as total_orders_amount'),
                        \DB::raw('COALESCE(SUM(po.price * po.quantity), 0) * ' . (float)($market->admin_commission ?? 0) . ' / 100 as commission'),
                        \DB::raw('COUNT(DISTINCT o.id) as orders_count')
                    )
                    ->first();

                $totalOrdersAmount = (float)($marketData->total_orders_amount ?? 0);
                $currentDebt = (float)($marketData->commission ?? 0);

                // تفاصيل الطلبات غير المسواة (صف لكل منتج مطلوب — مثل Export Admin Commissions)
                $details = \DB::table('product_orders as po')
                    ->join('orders as o', 'o.id', '=', 'po.order_id')
                    ->join('products as p', 'p.id', '=', 'po.product_id')
                    ->leftJoin('product_order_options as poo', 'poo.product_order_id', '=', 'po.id')
                    ->leftJoin('options as op', 'op.id', '=', 'poo.option_id')
                    ->where('p.market_id', $market->id)
                    ->where('o.order_status_id', $status)
                    ->where('o.admin_commission_paid', 0)
                    ->select(
                        'po.id as po_id',
                        'p.name as product_name',
                        'po.price',
                        'po.quantity',
                        'o.id as order_id',
                        'o.created_at',
                        'op.name as option_name'
                    )
                    ->orderBy('o.id', 'desc')
                    ->limit(500)
                    ->get();

                // تجميع الخيارات مع كل منتج
                $rows = [];
                foreach ($details as $d) {
                    $key = $d->po_id;
                    if (!isset($rows[$key])) {
                        $total = (float)$d->price * (int)$d->quantity;
                        $rows[$key] = [
                            'product_name' => $d->product_name,
                            'price' => round((float)$d->price, 2),
                            'quantity' => (int)$d->quantity,
                            'total' => round($total, 2),
                            'commission' => round($total * (float)($market->admin_commission ?? 0) / 100, 2),
                            'order_id' => $d->order_id,
                            'ordered_at' => Carbon::parse($d->created_at)->setTimezone($tz)->format('Y-m-d H:i'),
                            'options' => [],
                        ];
                    }
                    if (!empty($d->option_name)) {
                        $rows[$key]['options'][] = $d->option_name;
                    }
                }
                $rows = array_values($rows);

                return [
                    'id' => $market->id,
                    'name' => $market->name,
                    'admin_commission' => (float)($market->admin_commission ?? 0),
                    'orders_count' => (int)($marketData->orders_count ?? 0),
                    'total_orders_amount' => round($totalOrdersAmount, 2),
                    'debt' => round($currentDebt, 2),
                    'details' => $rows,
                ];
            })
            ->where('debt', '>', 0)
            ->values();

        // ===== فلكسي الموزعين (دور driver) النشطين آخر 30 يوم =====
        // "النشط" = له طلب توصيل مكتمل آخر 30 يوم (orders.driver_id = users.id)
        $flexiUsers = \DB::table('users as u')
            ->join('model_has_roles as mhr', function ($j) {
                $j->on('mhr.model_id', '=', 'u.id')
                  ->where('mhr.model_type', '=', 'App\\Models\\User')
                  ->where('mhr.role_id', '=', 5);
            })
            ->join('orders as o', function ($j) use ($status) {
                $j->on('o.driver_id', '=', 'u.id')
                  ->where('o.order_status_id', '=', $status)
                  ->where('o.created_at', '>=', \DB::raw('DATE_SUB(NOW(), INTERVAL 30 DAY)'));
            })
            ->groupBy('u.id', 'u.name', 'u.phone', 'u.credit')
            ->orderByRaw('COUNT(o.id) DESC')
            ->get([
                'u.id',
                'u.name',
                'u.phone',
                'u.credit',
                \DB::raw('COUNT(o.id) as orders_30'),
            ]);

        $flexi = [
            'count' => $flexiUsers->count(),
            'total' => (int) $flexiUsers->sum('credit'),
            'data'  => $flexiUsers->map(function ($u) {
                return [
                    'id'        => $u->id,
                    'name'      => $u->name,
                    'phone'     => $u->phone,
                    'credit'    => (int) $u->credit,
                    'orders_30' => (int) $u->orders_30,
                ];
            })->values(),
        ];

        return response()->json([
            'success' => true,
            'data' => $markets,
            'total_debts' => $markets->sum('debt'),
            'total_orders_amount' => $markets->sum('total_orders_amount'),
            'flexi' => $flexi,
        ]);

    } catch (\Exception $e) {
        return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
    }
}
}

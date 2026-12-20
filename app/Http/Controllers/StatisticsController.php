<?php

namespace App\Http\Controllers;

use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class StatisticsController extends Controller
{
    public function monthly(Request $request)
    {
        $authUser = $request->user();
        if (!$authUser || $authUser->role !== 'admin') {
            return response()->json(['message' => 'Nincs jogod ehhez a művelethez'], 401);
        }

        $month = $request->query('month');
        if (!$month) {
            return response()->json([
                'message' => 'Month parameter is required in the format YYYY-MM.'
            ], 400);
        }

        if (!preg_match('/^\d{4}-\d{2}$/', $month)) {
            return response()->json(['message' => 'Invalid month format. Use YYYY-MM.'], 400);
        }

        $all = DB::table('order_items')
            ->join('orders', 'order_items.order_id', '=', 'orders.id')
            ->join('order_schedules', 'orders.order_schedule_id', '=', 'order_schedules.id')
            ->join('products', 'order_items.product_id', '=', 'products.id')
            ->select(
                'products.id as product_id',
                'products.name as product_name',
                DB::raw('SUM(order_items.quantity) as quantity')
            )
            ->where('orders.status', 'completed')
            ->where('order_schedules.available_date', 'like', "$month%")
            ->groupBy('products.id', 'products.name')
            ->get();

        $paid = DB::table('order_items')
            ->join('orders', 'order_items.order_id', '=', 'orders.id')
            ->join('order_schedules', 'orders.order_schedule_id', '=', 'order_schedules.id')
            ->join('products', 'order_items.product_id', '=', 'products.id')
            ->select(
                'products.id as product_id',
                'products.name as product_name',
                DB::raw('SUM(order_items.quantity) as quantity'),
                DB::raw('SUM(order_items.quantity * order_items.unit_price) as income')
            )
            ->where('orders.status', 'completed')
            ->where('orders.is_paying', true)
            ->where('order_schedules.available_date', 'like', "$month%")
            ->groupBy('products.id', 'products.name')
            ->get();

        $costs = DB::table('costs')
            ->select('id', 'name', 'amount', 'month')
            ->where('month', 'like', "$month%")
            ->orderBy('name', 'asc')
            ->get();

        return response()->json([
            'sales' => [
                'all' => $all,
                'paid' => $paid,
            ],
            'costs' => $costs,
        ]);
    }

    /**
     * Havi vásárlói rangsor fizetett összeg szerint: ?month=YYYY-MM
     */
    public function monthlyTop(Request $request)
    {
        $authUser = $request->user();
        if (!$authUser || $authUser->role !== 'admin') {
            return response()->json(['message' => 'Nincs jogod ehhez a művelethez'], 401);
        }

        $month = $request->query('month');
        if (!$month) {
            return response()->json(['message' => 'Month parameter is required in the format YYYY-MM.'], 400);
        }
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            return response()->json(['message' => 'Invalid month format. Use YYYY-MM.'], 400);
        }

        $from = Carbon::createFromFormat('Y-m-d', "$month-01")->startOfMonth();

        return response()->json([
            'customers' => $this->topCustomers($from->toDateString(), $from->copy()->endOfMonth()->toDateString()),
        ]);
    }

    /**
     * Éves vásárlói rangsor fizetett összeg szerint: ?year=YYYY
     */
    public function yearlyTop(Request $request)
    {
        $authUser = $request->user();
        if (!$authUser || $authUser->role !== 'admin') {
            return response()->json(['message' => 'Nincs jogod ehhez a művelethez'], 401);
        }

        $year = $request->query('year');
        if (!$year) {
            return response()->json(['message' => 'Year parameter is required in the format YYYY.'], 400);
        }
        if (!preg_match('/^\d{4}$/', $year)) {
            return response()->json(['message' => 'Invalid year format. Use YYYY.'], 400);
        }

        return response()->json([
            'customers' => $this->topCustomers("$year-01-01", "$year-12-31"),
        ]);
    }

    /**
     * Teljesített + fizetős rendelések vevőnként (a kassza névtelen rendelései nélkül),
     * fizetett összeg szerint csökkenő sorrendben.
     */
    private function topCustomers(string $from, string $to): array
    {
        return DB::table('order_items')
            ->join('orders', 'order_items.order_id', '=', 'orders.id')
            ->join('order_schedules', 'orders.order_schedule_id', '=', 'order_schedules.id')
            ->join('products', 'order_items.product_id', '=', 'products.id')
            ->join('customers', 'orders.customer_id', '=', 'customers.id')
            ->leftJoin('users', 'customers.user_id', '=', 'users.id')
            ->where('orders.status', 'completed')
            ->where('orders.is_paying', true)
            ->whereBetween('order_schedules.available_date', [$from, $to])
            ->groupBy('customers.id', 'customers.name', 'customers.user_id', 'users.name')
            ->select(
                'customers.id as customer_id',
                DB::raw('COALESCE(users.name, customers.name) as name'),
                'customers.user_id',
                DB::raw('COUNT(DISTINCT orders.id) as order_count'),
                DB::raw('SUM(order_items.quantity) as total_quantity'),
                DB::raw('SUM(order_items.quantity * COALESCE(order_items.unit_price, products.price)) as total_paid')
            )
            ->orderByDesc('total_paid')
            ->orderByDesc('total_quantity')
            ->orderBy('name')
            ->get()
            ->map(fn ($row) => [
                'customer_id' => (int) $row->customer_id,
                'name' => $row->name,
                'is_registered' => $row->user_id !== null,
                'order_count' => (int) $row->order_count,
                'total_quantity' => (int) $row->total_quantity,
                'total_paid' => round((float) $row->total_paid, 2),
            ])
            ->all();
    }

    public function yearly(Request $request)
    {
        $authUser = $request->user();
        if (!$authUser || $authUser->role !== 'admin') {
            return response()->json(['message' => 'Nincs jogod ehhez a művelethez'], 401);
        }

        $year = $request->query('year');
        if (!$year) {
            return response()->json([
                'message' => 'Year parameter is required in the format YYYY.'
            ], 400);
        }

        if (!preg_match('/^\d{4}$/', $year)) {
            return response()->json(['message' => 'Invalid year format. Use YYYY.'], 400);
        }

        $all = DB::table('order_items')
            ->join('orders', 'order_items.order_id', '=', 'orders.id')
            ->join('order_schedules', 'orders.order_schedule_id', '=', 'order_schedules.id')
            ->join('products', 'order_items.product_id', '=', 'products.id')
            ->select(
                'products.id as product_id',
                'products.name as product_name',
                DB::raw('SUM(order_items.quantity) as quantity')
            )
            ->where('orders.status', 'completed')
            ->where('order_schedules.available_date', 'like', "$year%")
            ->groupBy('products.id', 'products.name')
            ->get();

        $paid = DB::table('order_items')
            ->join('orders', 'order_items.order_id', '=', 'orders.id')
            ->join('order_schedules', 'orders.order_schedule_id', '=', 'order_schedules.id')
            ->join('products', 'order_items.product_id', '=', 'products.id')
            ->select(
                'products.id as product_id',
                'products.name as product_name',
                DB::raw('SUM(order_items.quantity) as quantity'),
                DB::raw('SUM(order_items.quantity * order_items.unit_price) as income')
            )
            ->where('orders.status', 'completed')
            ->where('orders.is_paying', true)
            ->where('order_schedules.available_date', 'like', "$year%")
            ->groupBy('products.id', 'products.name')
            ->get();

        $costs = DB::table('costs')
            ->select('name', DB::raw('SUM(amount) as amount'))
            ->where('month', 'like', "$year%")
            ->groupBy('name')
            ->orderBy('name')
            ->get();

        return response()->json([
            'sales' => [
                'all' => $all,
                'paid' => $paid,
            ],
            'costs' => $costs,
        ]);
    }
}

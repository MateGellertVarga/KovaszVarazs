<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\CustomerAlias;
use App\Models\Order;
use App\Services\CustomerDuplicateFinder;
use App\Services\CustomerMerger;
use App\Services\CustomerNameNormalizer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class CustomerController extends Controller
{
    /**
     * Vevők listája (opcionális kereséssel, pl. automatikus kiegészítéshez): ?search=kiss
     */
    public function index(Request $request)
    {
        $query = Customer::with(['user', 'aliases'])->withCount('orders');

        $searchKey = CustomerNameNormalizer::key((string) $request->query('search', ''));
        foreach (array_filter(explode(' ', $searchKey)) as $token) {
            $query->where(function ($q) use ($token) {
                $q->whereHas('aliases', fn ($a) => $a->where('alias_key', 'like', "%{$token}%"))
                    ->orWhereHas('user', fn ($u) => $u->whereRaw('LOWER(name) LIKE ?', ["%{$token}%"]));
            });
        }

        $customers = $query->get()
            ->map(fn (Customer $c) => $this->toArray($c))
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();

        return response()->json($customers);
    }

    /**
     * Valószínűleg azonos vevők (összevonási javaslatok), pontszám szerint csökkenő sorrendben.
     */
    public function duplicates(CustomerDuplicateFinder $finder)
    {
        return response()->json($finder->find());
    }

    /**
     * Megjelenített név módosítása (regisztrált usernél a user neve látszik, azt nem írja felül).
     */
    public function update(Request $request, Customer $customer)
    {
        $validated = $request->validate(
            ['name' => 'required|string|max:255'],
            ['name.required' => 'Név megadása kötelező', 'name.string' => 'Név formátuma nem megfelelő']
        );

        $customer->update(['name' => trim($validated['name'])]);

        return response()->json($this->toArray($customer->load(['user', 'aliases'])->loadCount('orders')));
    }

    /**
     * Más vevők beolvasztása ebbe: { "source_ids": [12, 34] }
     */
    public function merge(Request $request, Customer $customer, CustomerMerger $merger)
    {
        $validated = $request->validate(
            [
                'source_ids' => 'required|array|min:1',
                'source_ids.*' => 'integer|distinct|exists:customers,id',
            ],
            [
                'source_ids.required' => 'Összevonandó vevő megadása kötelező',
                'source_ids.*.exists' => 'Vevő nem létezik',
            ]
        );

        $sources = Customer::whereIn('id', $validated['source_ids'])->where('id', '!=', $customer->id)->get();

        try {
            $merged = $merger->merge($customer, $sources);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($this->toArray($merged->load(['user', 'aliases'])->loadCount('orders')));
    }

    /**
     * Két vevő megjelölése "nem ugyanaz a személy"-ként: { "customer_ids": [12, 34] }
     */
    public function markDistinct(Request $request)
    {
        $validated = $request->validate(
            [
                'customer_ids' => 'required|array|size:2',
                'customer_ids.*' => 'integer|distinct|exists:customers,id',
            ],
            [
                'customer_ids.size' => 'Pontosan két vevőt kell megadni',
                'customer_ids.*.exists' => 'Vevő nem létezik',
            ]
        );

        [$a, $b] = [min($validated['customer_ids']), max($validated['customer_ids'])];
        DB::table('customer_distinct_pairs')->insertOrIgnore(['customer_a_id' => $a, 'customer_b_id' => $b]);

        return response()->json(['message' => 'Megjelölve: nem ugyanaz a személy.']);
    }

    /**
     * Egy írásmód leválasztása új vevőként (téves összevonás javítása). Az ehhez az írásmódhoz
     * tartozó, kézzel felvitt rendelések is átkerülnek az új vevőhöz.
     */
    public function detachAlias(Customer $customer, CustomerAlias $alias)
    {
        if ($alias->customer_id !== $customer->id) {
            return response()->json(['message' => 'Az írásmód nem ehhez a vevőhöz tartozik.'], 404);
        }
        if ($customer->aliases()->count() < 2) {
            return response()->json(['message' => 'A vevő egyetlen írásmódja nem választható le.'], 422);
        }

        $newCustomer = DB::transaction(function () use ($customer, $alias) {
            $newCustomer = Customer::create(['name' => $alias->alias]);
            $alias->update(['customer_id' => $newCustomer->id]);

            $orderIds = Order::where('customer_id', $customer->id)
                ->whereNull('user_id')
                ->get(['id', 'customer_name'])
                ->filter(fn ($o) => CustomerNameNormalizer::key($o->customer_name) === $alias->alias_key)
                ->pluck('id');
            Order::whereIn('id', $orderIds)->update(['customer_id' => $newCustomer->id]);

            return $newCustomer;
        });

        return response()->json([
            'customer' => $this->toArray($customer->load(['user', 'aliases'])->loadCount('orders')),
            'new_customer' => $this->toArray($newCustomer->load(['user', 'aliases'])->loadCount('orders')),
        ]);
    }

    private function toArray(Customer $customer): array
    {
        return [
            'id' => $customer->id,
            'name' => $customer->display_name,
            'is_registered' => $customer->user_id !== null,
            'user_id' => $customer->user_id,
            'order_count' => (int) ($customer->orders_count ?? 0),
            'aliases' => $customer->aliases->map(fn ($a) => ['id' => $a->id, 'alias' => $a->alias])->values()->all(),
        ];
    }
}

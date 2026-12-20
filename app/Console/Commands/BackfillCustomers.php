<?php

namespace App\Console\Commands;

use App\Models\Customer;
use App\Models\CustomerAlias;
use App\Models\Order;
use App\Models\User;
use App\Services\CustomerNameNormalizer;
use App\Services\CustomerResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * A meglévő rendeléseket vevőkhöz rendeli (minden évre). Többször is futtatható:
 * csak a még vevő nélküli rendelésekkel foglalkozik.
 *
 * Két fázisban dolgozik, hogy távoli adatbázison is gyors legyen és ne tartson sokáig zárolást:
 *  1) tervezés: csak olvas, a hozzárendelést memóriában számolja ki
 *  2) végrehajtás: néhány tömeges INSERT/UPDATE egy rövid tranzakcióban
 *
 *   php artisan customers:backfill --dry-run   # csak a tervet mutatja, semmit nem ír
 *   php artisan customers:backfill
 */
class BackfillCustomers extends Command
{
    protected $signature = 'customers:backfill {--dry-run : Csak megmutatja, mi történne; semmit nem ír}';

    protected $description = 'Vevők létrehozása és a meglévő rendelések vevőhöz rendelése';

    private const CHUNK = 500;

    public function handle(CustomerResolver $resolver): int
    {
        $dryRun = (bool) $this->option('dry-run');

        // 1) Regisztrált (nem admin) userek vevője. Admin nem vevő: az ő user_id-jával mentett
        //    rendeléseknél a beírt név számít.
        $users = User::where('role', '!=', 'admin')->orderBy('id')->get(['id', 'name']);
        $userCustomer = Customer::whereNotNull('user_id')->pluck('id', 'user_id')->all();
        $missingUsers = $users->filter(fn ($u) => !isset($userCustomer[$u->id]));

        if (!$dryRun) {
            // kevés user van; a resolver a már pontosan ezen a néven felvitt vevőt is a userhez köti
            foreach ($missingUsers as $user) {
                $userCustomer[$user->id] = $resolver->forUser($user)->id;
            }
            $aliasMap = CustomerAlias::pluck('customer_id', 'alias_key')->all();
        } else {
            // ugyanaz, mint a CustomerResolver::forUser, csak memóriában
            $aliasMap = CustomerAlias::pluck('customer_id', 'alias_key')->all();
            $hasUser = array_flip(array_values($userCustomer));
            foreach ($missingUsers as $user) {
                $key = CustomerNameNormalizer::key($user->name);
                if ($key !== '' && isset($aliasMap[$key]) && !isset($hasUser[$aliasMap[$key]])) {
                    $userCustomer[$user->id] = $aliasMap[$key];
                    $hasUser[$aliasMap[$key]] = true;
                    continue;
                }
                $userCustomer[$user->id] = 'user:' . $user->id;
                if ($key !== '' && !isset($aliasMap[$key])) {
                    $aliasMap[$key] = 'user:' . $user->id;
                }
            }
        }

        // 2) Terv a vevő nélküli rendelésekre
        $adminIds = array_flip(User::where('role', 'admin')->pluck('id')->all());
        $orders = Order::whereNull('customer_id')->orderBy('id')->get(['id', 'user_id', 'customer_name']);

        $assign = [];    // order_id => customer_id | 'new:<kulcs>' | 'user:<id>'
        $newByKey = [];  // kulcs => megjelenített név
        $anonymous = 0;
        foreach ($orders as $order) {
            if ($order->user_id && !isset($adminIds[$order->user_id]) && isset($userCustomer[$order->user_id])) {
                $assign[$order->id] = $userCustomer[$order->user_id];
                continue;
            }
            if (CustomerNameNormalizer::isAnonymous($order->customer_name)) {
                $anonymous++;
                continue;
            }
            $key = CustomerNameNormalizer::key($order->customer_name);
            if (isset($aliasMap[$key])) {
                $assign[$order->id] = $aliasMap[$key];
            } else {
                $newByKey[$key] ??= CustomerNameNormalizer::clean($order->customer_name);
                $assign[$order->id] = 'new:' . $key;
            }
        }

        $this->info('Regisztrált userek új vevője: ' . $missingUsers->count());
        $this->info('Név alapján létrejövő új vevők: ' . count($newByKey));
        $this->info('Vevőhöz rendelendő rendelések: ' . count($assign));
        $this->info("Névtelen (pl. kassza) rendelések, vevő nélkül: $anonymous");

        if ($dryRun) {
            $this->info('Vevők összesen utána: ' . (Customer::count() + $missingUsers->count() + count($newByKey)));
            $this->warn('Dry run: semmi nem lett elmentve.');
            return self::SUCCESS;
        }

        // 3) Végrehajtás egy rövid tranzakcióban
        DB::transaction(function () use (&$assign, $newByKey) {
            $newIds = $this->insertCustomers($newByKey);
            foreach ($assign as $orderId => $target) {
                if (is_string($target) && str_starts_with($target, 'new:')) {
                    $assign[$orderId] = $newIds[substr($target, 4)];
                }
            }
            $this->updateOrders($assign);
        });

        $this->info('Vevők összesen: ' . Customer::count());
        return self::SUCCESS;
    }

    /**
     * Új vevők és írásmódjaik tömeges beszúrása.
     *
     * @param  array<string, string>  $newByKey  kulcs => név
     * @return array<string, int>  kulcs => új vevő id
     */
    private function insertCustomers(array $newByKey): array
    {
        if (!$newByKey) {
            return [];
        }

        $ids = [];
        if (DB::connection()->getDriverName() === 'pgsql') {
            // azonosítók előre lefoglalva egy lekérdezéssel, így a beszúrás néhány utasítás
            $seq = DB::selectOne("SELECT pg_get_serial_sequence('customers', 'id') AS seq")->seq;
            $reserved = array_column(
                DB::select('SELECT nextval(?) AS id FROM generate_series(1, ?)', [$seq, count($newByKey)]),
                'id'
            );
            $ids = array_combine(array_keys($newByKey), array_map('intval', $reserved));
            foreach (array_chunk($ids, self::CHUNK, true) as $chunk) {
                DB::table('customers')->insert(array_map(
                    fn ($key, $id) => ['id' => $id, 'name' => $newByKey[$key], 'user_id' => null],
                    array_keys($chunk),
                    $chunk
                ));
            }
        } else {
            foreach ($newByKey as $key => $name) {
                $ids[$key] = DB::table('customers')->insertGetId(['name' => $name, 'user_id' => null]);
            }
        }

        foreach (array_chunk($ids, self::CHUNK, true) as $chunk) {
            DB::table('customer_aliases')->insert(array_map(
                fn ($key, $id) => ['customer_id' => $id, 'alias' => $newByKey[$key], 'alias_key' => $key],
                array_keys($chunk),
                $chunk
            ));
        }

        return $ids;
    }

    /**
     * @param  array<int, int>  $assign  order_id => customer_id
     */
    private function updateOrders(array $assign): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            foreach (array_chunk($assign, self::CHUNK, true) as $chunk) {
                $values = implode(', ', array_fill(0, count($chunk), '(?::bigint, ?::bigint)'));
                $bindings = [];
                foreach ($chunk as $orderId => $customerId) {
                    $bindings[] = (int) $orderId;
                    $bindings[] = (int) $customerId;
                }
                DB::update(
                    "UPDATE orders SET customer_id = v.customer_id
                     FROM (VALUES $values) AS v(order_id, customer_id)
                     WHERE orders.id = v.order_id AND orders.customer_id IS NULL",
                    $bindings
                );
            }
            return;
        }

        $byCustomer = [];
        foreach ($assign as $orderId => $customerId) {
            $byCustomer[(int) $customerId][] = $orderId;
        }
        foreach ($byCustomer as $customerId => $orderIds) {
            foreach (array_chunk($orderIds, self::CHUNK) as $chunk) {
                Order::whereIn('id', $chunk)->whereNull('customer_id')->update(['customer_id' => $customerId]);
            }
        }
    }
}

<?php

namespace App\Console\Commands;

use App\Models\Customer;
use App\Models\Order;
use App\Models\User;
use App\Services\CustomerResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * A meglévő rendeléseket vevőkhöz rendeli (minden évre). Többször is futtatható:
 * csak a még vevő nélküli rendelésekkel foglalkozik.
 *
 *   php artisan customers:backfill --dry-run   # csak megmutatja, mi történne
 *   php artisan customers:backfill
 */
class BackfillCustomers extends Command
{
    protected $signature = 'customers:backfill {--dry-run : Visszagörgeti a változásokat, csak összesít}';

    protected $description = 'Vevők létrehozása és a meglévő rendelések vevőhöz rendelése';

    public function handle(CustomerResolver $resolver): int
    {
        $dryRun = (bool) $this->option('dry-run');

        DB::beginTransaction();
        try {
            $customersBefore = Customer::count();

            // 1) Regisztrált (nem admin) userek előre, hogy a pontosan az ő nevükön felvitt kézi rendelések
            //    is hozzájuk kerüljenek. Admin nem vevő: az ő user_id-jával mentett rendeléseknél a beírt név számít.
            $users = User::where('role', '!=', 'admin')->orderBy('id')->get();
            foreach ($users as $user) {
                $resolver->forUser($user);
            }

            // 2) Vevő nélküli rendelések
            $assigned = 0;
            $anonymous = 0;
            Order::whereNull('customer_id')->orderBy('id')->chunkById(500, function ($orders) use ($resolver, &$assigned, &$anonymous) {
                foreach ($orders as $order) {
                    $customerId = $resolver->resolve($order->user_id, $order->customer_name);
                    if ($customerId === null) {
                        $anonymous++;
                        continue;
                    }
                    Order::where('id', $order->id)->update(['customer_id' => $customerId]);
                    $assigned++;
                }
            });

            $this->info('Új vevők: ' . (Customer::count() - $customersBefore));
            $this->info("Vevőhöz rendelt rendelések: $assigned");
            $this->info("Névtelen (pl. kassza) rendelések, vevő nélkül: $anonymous");
            $this->info('Vevők összesen: ' . Customer::count());

            if ($dryRun) {
                DB::rollBack();
                $this->warn('Dry run: semmi nem lett elmentve.');
            } else {
                DB::commit();
            }
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        return self::SUCCESS;
    }
}

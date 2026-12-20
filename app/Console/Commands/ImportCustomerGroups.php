<?php

namespace App\Console\Commands;

use App\Models\Customer;
use App\Models\CustomerAlias;
use App\Services\CustomerMerger;
use App\Services\CustomerNameNormalizer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Egyszeri import: előre eldöntött névösszevonások betöltése JSON fájlból (pl. a 2026-os kimutatás döntései).
 * A fájl formátuma:
 *   [ { "name": "Klaudia Gubicova", "aliases": ["Klaudi", "Klaudia Gubicova"] }, ... ]
 * A "name" lesz a vevő megjelenített neve (regisztrált usernél a user neve látszik).
 *
 * Két fázis: a terv csak olvas (a --dry-run itt meg is áll), a végrehajtás csoportonként
 * egy rövid tranzakció, így távoli adatbázison sem tart sokáig zárolást.
 *
 *   php artisan customers:import-groups customer-groups.json --dry-run
 */
class ImportCustomerGroups extends Command
{
    protected $signature = 'customers:import-groups {file : JSON fájl útvonala} {--dry-run : Csak megmutatja, mi történne; semmit nem ír}';

    protected $description = 'Vevő-összevonások importálása JSON fájlból';

    public function handle(CustomerMerger $merger): int
    {
        $path = $this->argument('file');
        if (!is_file($path)) {
            $this->error("Nem található: $path");
            return self::FAILURE;
        }
        $groups = json_decode(file_get_contents($path), true);
        if (!is_array($groups)) {
            $this->error('Érvénytelen JSON.');
            return self::FAILURE;
        }

        // ---- Terv (csak olvasás) ----
        $aliasMap = CustomerAlias::pluck('customer_id', 'alias_key')->all();
        $aliasKeysByCustomer = [];
        foreach ($aliasMap as $key => $customerId) {
            $aliasKeysByCustomer[$customerId][$key] = true;
        }
        $customers = Customer::get(['id', 'name', 'user_id'])->keyBy('id');
        $orderCounts = DB::table('orders')->whereNotNull('customer_id')
            ->groupBy('customer_id')
            ->select('customer_id', DB::raw('COUNT(*) as cnt'))
            ->pluck('cnt', 'customer_id')->all();

        $plan = [];     // [target_id, [source_ids], new_name|null]
        $missing = [];
        $conflicts = [];
        $owner = [];    // customer_id => csoport neve (egy vevő csak egy csoportba kerülhet)
        foreach ($groups as $group) {
            $name = trim((string) ($group['name'] ?? ''));
            $spellings = array_unique(array_filter(array_merge([$name], $group['aliases'] ?? [])));

            $ids = [];
            foreach ($spellings as $spelling) {
                $customerId = $aliasMap[CustomerNameNormalizer::key($spelling)] ?? null;
                if ($customerId) {
                    $ids[$customerId] = true;
                } elseif ($spelling !== $name) {
                    $missing[] = $spelling;
                }
            }
            $ids = array_keys($ids);
            if (!$ids) {
                continue;
            }

            foreach ($ids as $id) {
                if (isset($owner[$id]) && $owner[$id] !== $name) {
                    $conflicts[] = "{$name}: a(z) #{$id} vevő már a(z) {$owner[$id]} csoportban van";
                    continue 2;
                }
            }
            $registered = array_values(array_filter($ids, fn ($id) => $customers[$id]->user_id !== null));
            if (count($registered) > 1) {
                $conflicts[] = "{$name}: több regisztrált felhasználó egy csoportban";
                continue;
            }

            // cél: regisztrált user vevője, különben akinek írásmódja egyezik a csoport nevével, különben a legtöbb rendelésű
            $nameKey = CustomerNameNormalizer::key($name);
            $target = $registered[0]
                ?? (collect($ids)->first(fn ($id) => isset($aliasKeysByCustomer[$id][$nameKey]))
                ?? collect($ids)->sortByDesc(fn ($id) => $orderCounts[$id] ?? 0)->first());
            $sources = array_values(array_diff($ids, [$target]));

            foreach ($ids as $id) {
                $owner[$id] = $name;
            }
            $newName = ($name !== '' && $customers[$target]->name !== $name) ? $name : null;
            if ($sources || $newName) {
                $plan[] = [$target, $sources, $newName];
            }
        }

        $mergeCount = array_sum(array_map(fn ($p) => count($p[1]), $plan));
        $renameCount = count(array_filter($plan, fn ($p) => $p[2] !== null));
        $this->info("Beolvasztandó vevők: $mergeCount, átnevezendő: $renameCount, vevők összesen utána: "
            . ($customers->count() - $mergeCount));
        if ($missing) {
            $this->warn('Az adatban nem talált írásmódok: ' . implode(', ', array_unique($missing)));
        }
        foreach ($conflicts as $conflict) {
            $this->error("Kihagyva: $conflict");
        }

        if ($this->option('dry-run')) {
            $this->warn('Dry run: semmi nem lett elmentve.');
            return self::SUCCESS;
        }

        // ---- Végrehajtás: csoportonként rövid tranzakció ----
        foreach ($plan as [$targetId, $sourceIds, $newName]) {
            DB::transaction(function () use ($merger, $targetId, $sourceIds, $newName) {
                $target = Customer::findOrFail($targetId);
                if ($sourceIds) {
                    $merger->merge($target, Customer::whereIn('id', $sourceIds)->get());
                }
                if ($newName !== null) {
                    $target->update(['name' => $newName]);
                }
            });
        }

        $this->info('Kész. Vevők összesen: ' . Customer::count());
        return self::SUCCESS;
    }
}

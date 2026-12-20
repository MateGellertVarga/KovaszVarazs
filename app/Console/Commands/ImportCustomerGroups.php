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
 *   php artisan customers:import-groups storage/app/private/customer-groups.json --dry-run
 */
class ImportCustomerGroups extends Command
{
    protected $signature = 'customers:import-groups {file : JSON fájl útvonala} {--dry-run : Visszagörgeti a változásokat}';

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

        $dryRun = (bool) $this->option('dry-run');
        $merged = 0;
        $renamed = 0;
        $missing = [];
        $conflicts = [];

        DB::beginTransaction();
        try {
            foreach ($groups as $group) {
                $name = trim((string) ($group['name'] ?? ''));
                $spellings = array_unique(array_filter(array_merge([$name], $group['aliases'] ?? [])));

                $customers = collect();
                foreach ($spellings as $spelling) {
                    $alias = CustomerAlias::where('alias_key', CustomerNameNormalizer::key($spelling))->first();
                    if ($alias) {
                        $customers->put($alias->customer_id, $alias->customer_id);
                    } elseif ($spelling !== $name) {
                        $missing[] = $spelling;
                    }
                }
                if ($customers->isEmpty()) {
                    continue;
                }

                $customers = Customer::whereIn('id', $customers->values())->get();
                // cél: regisztrált user vevője, különben amelyiknek a kulcsa a csoport nevével egyezik, különben a legtöbb rendelésű
                $nameKey = CustomerNameNormalizer::key($name);
                $target = $customers->firstWhere('user_id', '!=', null)
                    ?? $customers->first(fn ($c) => $c->aliases()->where('alias_key', $nameKey)->exists())
                    ?? $customers->sortByDesc(fn ($c) => $c->orders()->count())->first();

                try {
                    $merger->merge($target, $customers->where('id', '!=', $target->id));
                    $merged += $customers->count() - 1;
                } catch (\InvalidArgumentException $e) {
                    $conflicts[] = $e->getMessage();
                    continue;
                }

                if ($name !== '' && $target->name !== $name) {
                    $target->update(['name' => $name]);
                    $renamed++;
                }
            }

            $this->info("Beolvasztott vevők: $merged, átnevezve: $renamed, vevők összesen: " . Customer::count());
            if ($missing) {
                $this->warn('Az adatban nem talált írásmódok: ' . implode(', ', array_unique($missing)));
            }
            foreach ($conflicts as $conflict) {
                $this->error("Kihagyva: $conflict");
            }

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

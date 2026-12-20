<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\CustomerAlias;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Rendelés mentésekor eldönti, melyik vevőhöz tartozik a rendelés.
 *
 *  - van user_id  -> a userhez tartozó vevő (ha kell, létrehozza)
 *                    kivéve, ha a user admin: az admin mások nevében rendel, ott a beírt név számít
 *  - csak név     -> a normalizált kulcs alapján meglévő vevő, különben új vevő
 *  - névtelen     -> null (pl. kassza "#12345"), nem kerül a rangsorba
 */
class CustomerResolver
{
    public function resolve(?int $userId, ?string $customerName): ?int
    {
        if ($userId) {
            $user = User::find($userId);
            if ($user && $user->role !== 'admin') {
                return $this->forUser($user)->id;
            }
        }

        if (CustomerNameNormalizer::isAnonymous($customerName)) {
            return null;
        }

        return $this->forName($customerName)->id;
    }

    public function forUser(User $user): Customer
    {
        $customer = Customer::where('user_id', $user->id)->first();
        if ($customer) {
            return $customer;
        }

        $key = CustomerNameNormalizer::key($user->name);
        $alias = $key !== '' ? CustomerAlias::with('customer')->where('alias_key', $key)->first() : null;

        // Ha az admin már korábban felvitte pontosan ezzel a névvel (és még nincs userhez kötve),
        // akkor az a vevő lesz a useré, így a regisztráció előtti rendelései is hozzá tartoznak.
        if ($alias && $alias->customer && $alias->customer->user_id === null) {
            $alias->customer->update(['user_id' => $user->id, 'name' => $user->name]);
            return $alias->customer;
        }

        return $this->createSafely(function () use ($user, $key, $alias) {
            $customer = Customer::create(['name' => $user->name, 'user_id' => $user->id]);
            if ($key !== '' && !$alias) {
                $customer->aliases()->create(['alias' => $user->name, 'alias_key' => $key]);
            }
            return $customer;
        }, fn () => Customer::where('user_id', $user->id)->first());
    }

    public function forName(string $customerName): Customer
    {
        $key = CustomerNameNormalizer::key($customerName);

        $alias = CustomerAlias::with('customer')->where('alias_key', $key)->first();
        if ($alias && $alias->customer) {
            return $alias->customer;
        }

        $clean = CustomerNameNormalizer::clean($customerName);

        return $this->createSafely(function () use ($clean, $key) {
            $customer = Customer::create(['name' => $clean]);
            $customer->aliases()->create(['alias' => $clean, 'alias_key' => $key]);
            return $customer;
        }, fn () => CustomerAlias::where('alias_key', $key)->first()?->customer);
    }

    /**
     * Létrehozás savepointban: ha párhuzamos kérés közben már létrehozta (egyedi kulcs ütközés),
     * akkor a már létezőt adja vissza ahelyett, hogy a teljes tranzakció elhasalna.
     */
    private function createSafely(callable $create, callable $refetch): Customer
    {
        try {
            return DB::transaction($create);
        } catch (QueryException $e) {
            $existing = $refetch();
            if ($existing) {
                return $existing;
            }
            throw $e;
        }
    }
}

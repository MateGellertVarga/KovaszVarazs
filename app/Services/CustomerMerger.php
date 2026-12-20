<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\CustomerAlias;
use App\Models\Order;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class CustomerMerger
{
    /**
     * A forrás vevőket beolvasztja a célba: rendeléseik és írásmódjaik a célhoz kerülnek,
     * a források törlődnek. Két különböző regisztrált user nem vonható össze.
     *
     * @param  iterable<Customer>  $sources
     */
    public function merge(Customer $target, iterable $sources): Customer
    {
        return DB::transaction(function () use ($target, $sources) {
            foreach ($sources as $source) {
                if ($source->id === $target->id) {
                    continue;
                }

                if ($source->user_id && $target->user_id && $source->user_id !== $target->user_id) {
                    throw new InvalidArgumentException(
                        "Két regisztrált felhasználó nem vonható össze ({$target->display_name}, {$source->display_name})."
                    );
                }

                if ($source->user_id && !$target->user_id) {
                    $userId = $source->user_id;
                    $source->update(['user_id' => null]); // egyedi index miatt előbb el kell venni
                    $target->update(['user_id' => $userId]);
                }

                Order::where('customer_id', $source->id)->update(['customer_id' => $target->id]);
                CustomerAlias::where('customer_id', $source->id)->update(['customer_id' => $target->id]);
                DB::table('customer_distinct_pairs')
                    ->where('customer_a_id', $source->id)
                    ->orWhere('customer_b_id', $source->id)
                    ->delete();

                $source->delete();
            }

            return $target->refresh();
        });
    }
}

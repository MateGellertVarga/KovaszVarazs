<?php

namespace App\Services;

use App\Models\Customer;
use Illuminate\Support\Facades\DB;

/**
 * Valószínűleg azonos vevők keresése. SOHA nem von össze automatikusan, csak javasol:
 * az admin dönti el (összevonás vagy "nem ugyanaz" jelölés).
 *
 * Jelölt párok:
 *  - becenév / írásmód: becenév ("Dóri" = "Dóra"), kiejtés szerinti írás (sz/s, cs/č, y/i,
 *    dupla betű), szlovák -ová végződés ("Baginová" = "Bagin")
 *  - elgépelés: azonos tagszám, egy tag 1 betűvel tér el, és az nem ismert keresztnév
 *  - csak vezetéknév / csak keresztnév: egytagú név, amely 1-3 többtagú névben szerepel
 * A pontszámot a termékösszetétel hasonlósága is befolyásolja.
 */
class CustomerDuplicateFinder
{
    private const NICKNAMES = [
        'kati' => 'katalin', 'kata' => 'katalin', 'katus' => 'katalin', 'katika' => 'katalin', 'katka' => 'katalin', 'katarina' => 'katalin',
        'tibi' => 'tibor', 'dori' => 'dora', 'dorka' => 'dora', 'marti' => 'marta',
        'mari' => 'maria', 'marika' => 'maria', 'mariska' => 'maria', 'marcsi' => 'maria', 'mary' => 'maria',
        'szilvi' => 'szilvia', 'silvi' => 'szilvia', 'silvia' => 'szilvia',
        'tundi' => 'tunde', 'bobe' => 'erzsebet', 'bobike' => 'erzsebet', 'erzsi' => 'erzsebet', 'erzsike' => 'erzsebet',
        'andi' => 'andrea', 'andika' => 'andrea', 'evi' => 'eva', 'evike' => 'eva', 'evka' => 'eva',
        'laci' => 'laszlo', 'lacko' => 'laszlo', 'peti' => 'peter', 'zsuzsa' => 'zsuzsanna', 'zsuzsi' => 'zsuzsanna',
        'kriszti' => 'krisztina', 'kriszta' => 'krisztina', 'kristina' => 'krisztina',
        'hajni' => 'hajnalka', 'ildi' => 'ildiko', 'arpi' => 'arpad', 'roli' => 'roland', 'timi' => 'timea',
        'adri' => 'adrienn', 'adrika' => 'adrienn', 'brigi' => 'brigitta', 'klari' => 'klara', 'dia' => 'diana',
        'moni' => 'monika', 'csabi' => 'csaba', 'szabi' => 'szabolcs', 'zoli' => 'zoltan', 'feri' => 'ferenc',
        'jani' => 'janos', 'pisti' => 'istvan', 'gyuri' => 'gyorgy', 'karesz' => 'karoly', 'karcsi' => 'karoly',
        'agi' => 'agnes', 'juli' => 'julia', 'julcsi' => 'julia', 'orsi' => 'orsolya', 'niki' => 'nikoletta',
        'eszti' => 'eszter', 'reni' => 'renata', 'nori' => 'nora', 'norika' => 'nora', 'vali' => 'valeria',
        'ani' => 'aniko', 'imi' => 'imre', 'magdi' => 'magdolna', 'magdika' => 'magdolna', 'verus' => 'veronika',
        'heni' => 'henrietta', 'sanyi' => 'sandor', 'jutka' => 'judit', 'manci' => 'margit', 'mancika' => 'margit',
    ];

    private const EXTRA_GIVEN_NAMES = [
        'maria', 'marta', 'anna', 'eva', 'edit', 'ida', 'ilona', 'reka', 'rita', 'nora', 'dora', 'vera',
        'erika', 'emoke', 'anita', 'aneta', 'beata', 'judit', 'agata', 'lenka', 'jana', 'petra', 'linda',
        'tunde', 'timea', 'monika', 'zsofia', 'tibor', 'peter', 'pal', 'gabor', 'csaba', 'adam', 'denisa',
        'deni', 'ivi', 'iveta', 'kari', 'veronika', 'veroni', 'marian', 'gabi', 'gabriella', 'mico',
        'istvan', 'dezso', 'emese', 'lujza', 'andras', 'beatrix', 'helena', 'icu', 'icuka', 'csilla',
        'martina', 'zuzana', 'klaudia', 'klaudi', 'aniko', 'imre', 'flora', 'gyongyi', 'edina', 'attila',
    ];

    private array $knownGiven;

    public function __construct()
    {
        $this->knownGiven = array_flip(array_map(
            [self::class, 'phonetic'],
            array_unique(array_merge(array_values(self::NICKNAMES), self::EXTRA_GIVEN_NAMES))
        ));
    }

    /**
     * Kiejtés szerinti egységesítés: sz->s, cs->c, zs->z, cz->c, y->i, w->v, dupla betű -> szimpla,
     * szlovák női -ová végződés le.
     */
    public static function phonetic(string $token): string
    {
        $t = strtr($token, ['sz' => 's', 'cs' => 'c', 'zs' => 'z', 'cz' => 'c', 'y' => 'i', 'w' => 'v']);
        $t = preg_replace('/(.)\1+/', '$1', $t);
        if (strlen($t) > 5 && str_ends_with($t, 'ova')) {
            $t = substr($t, 0, -3);
        }
        return $t;
    }

    /**
     * Normalizált kulcsból (CustomerNameNormalizer::key) laza összehasonlító tagok.
     *
     * @return string[]
     */
    public static function fuzzyTokens(string $aliasKey): array
    {
        $tokens = array_map(
            fn ($t) => self::phonetic(self::NICKNAMES[$t] ?? $t),
            preg_split('/\s+/', trim($aliasKey), -1, PREG_SPLIT_NO_EMPTY)
        );
        sort($tokens);
        return $tokens;
    }

    /**
     * @return array<int, array{reason: string, score: float, product_similarity: ?float, customers: array}>
     */
    public function find(): array
    {
        $customers = Customer::with(['user', 'aliases'])->get()->keyBy('id');
        if ($customers->count() < 2) {
            return [];
        }

        $stats = DB::table('orders')
            ->leftJoin('order_items', 'order_items.order_id', '=', 'orders.id')
            ->whereNotNull('orders.customer_id')
            ->groupBy('orders.customer_id')
            ->select(
                'orders.customer_id',
                DB::raw('COUNT(DISTINCT orders.id) as order_count'),
                DB::raw("SUM(CASE WHEN orders.status = 'completed' AND orders.is_paying = true
                    THEN order_items.quantity * order_items.unit_price ELSE 0 END) as total_paid")
            )
            ->get()->keyBy('customer_id');

        $vectors = [];
        DB::table('orders')
            ->join('order_items', 'order_items.order_id', '=', 'orders.id')
            ->whereNotNull('orders.customer_id')
            ->groupBy('orders.customer_id', 'order_items.product_id')
            ->select('orders.customer_id', 'order_items.product_id', DB::raw('SUM(order_items.quantity) as qty'))
            ->get()
            ->each(function ($row) use (&$vectors) {
                $vectors[$row->customer_id][$row->product_id] = (int) $row->qty;
            });

        $distinct = [];
        foreach (DB::table('customer_distinct_pairs')->get() as $pair) {
            $distinct[$this->pairKey($pair->customer_a_id, $pair->customer_b_id)] = true;
        }

        // vevőnként a laza tagok minden írásmódhoz
        $tokenSets = [];
        foreach ($customers as $id => $customer) {
            foreach ($customer->aliases as $alias) {
                $tokenSets[$id][] = self::fuzzyTokens($alias->alias_key);
            }
            if ($customer->user) {
                $tokenSets[$id][] = self::fuzzyTokens(CustomerNameNormalizer::key($customer->user->name));
            }
        }

        $candidates = []; // pairKey => [reason, baseScore]
        $add = function (int $a, int $b, string $reason, float $score) use (&$candidates, $distinct, $customers) {
            $key = $this->pairKey($a, $b);
            if (isset($distinct[$key])) {
                return;
            }
            if ($customers[$a]->user_id && $customers[$b]->user_id) {
                return; // két regisztrált user úgysem vonható össze
            }
            if (!isset($candidates[$key]) || $candidates[$key][1] < $score) {
                $candidates[$key] = [$reason, $score];
            }
        };

        $ids = array_keys($tokenSets);
        $n = count($ids);
        for ($i = 0; $i < $n; $i++) {
            for ($j = $i + 1; $j < $n; $j++) {
                foreach ($tokenSets[$ids[$i]] as $ta) {
                    foreach ($tokenSets[$ids[$j]] as $tb) {
                        if ($ta === $tb) {
                            $add($ids[$i], $ids[$j], 'becenév / írásmód', 0.9);
                        } elseif ($this->isTypo($ta, $tb)) {
                            $add($ids[$i], $ids[$j], 'elgépelés', 0.8);
                        }
                    }
                }
            }
        }

        // egytagú név -> azok a vevők, akiknek többtagú nevében szerepel
        foreach ($tokenSets as $id => $sets) {
            foreach ($sets as $tokens) {
                if (count($tokens) !== 1 || strlen($tokens[0]) < 3) {
                    continue;
                }
                $token = $tokens[0];
                $matches = [];
                foreach ($tokenSets as $otherId => $otherSets) {
                    if ($otherId === $id) {
                        continue;
                    }
                    foreach ($otherSets as $otherTokens) {
                        if (count($otherTokens) > 1 && in_array($token, $otherTokens, true)) {
                            $matches[$otherId] = true;
                        }
                    }
                }
                if (!$matches || count($matches) > 3) {
                    continue; // túl sok jelölt (pl. "Kati") -> nem javaslunk
                }
                $isGiven = isset($this->knownGiven[$token]);
                $reason = $isGiven ? 'csak keresztnév' : 'csak vezetéknév';
                $score = $isGiven ? 0.5 : 0.7;
                if (count($matches) > 1) {
                    $reason .= ' (több jelölt)';
                    $score -= 0.1;
                }
                foreach (array_keys($matches) as $otherId) {
                    $add($id, $otherId, $reason, $score);
                }
            }
        }

        $result = [];
        foreach ($candidates as $key => [$reason, $base]) {
            [$a, $b] = array_map('intval', explode('-', $key));
            $similarity = $this->similarity($vectors[$a] ?? [], $vectors[$b] ?? []);
            $score = $similarity === null ? $base : $base * 0.7 + $similarity * 0.3;
            $summaries = [$this->summary($customers[$a], $stats), $this->summary($customers[$b], $stats)];
            usort($summaries, fn ($x, $y) => $y['total_paid'] <=> $x['total_paid']);
            $result[] = [
                'reason' => $reason,
                'score' => round($score, 2),
                'product_similarity' => $similarity === null ? null : round($similarity, 2),
                'customers' => $summaries,
            ];
        }

        usort($result, fn ($x, $y) => [$y['score'], $y['customers'][0]['total_paid']]
            <=> [$x['score'], $x['customers'][0]['total_paid']]);

        return $result;
    }

    private function isTypo(array $a, array $b): bool
    {
        if (count($a) !== count($b)) {
            return false;
        }
        $restA = $a;
        $restB = $b;
        foreach ($a as $token) {
            $idx = array_search($token, $restB, true);
            if ($idx !== false) {
                unset($restB[$idx]);
                unset($restA[array_search($token, $restA, true)]);
            }
        }
        if (count($restA) !== 1 || count($restB) !== 1) {
            return false;
        }
        $ta = reset($restA);
        $tb = reset($restB);
        $minLen = min(strlen($ta), strlen($tb));
        if ($minLen < 3 || (count($a) === 1 && $minLen < 6)) {
            return false;
        }
        if (isset($this->knownGiven[$ta]) || isset($this->knownGiven[$tb])) {
            return false; // keresztnevet nem találgatunk (Mária / Márta)
        }
        return levenshtein($ta, $tb) === 1;
    }

    /**
     * Termékösszetétel koszinusz-hasonlósága; kevés tételnél (min. 3 db mindkét oldalon) nem számolunk.
     */
    private function similarity(array $va, array $vb): ?float
    {
        if (array_sum($va) < 3 || array_sum($vb) < 3) {
            return null;
        }
        $dot = 0;
        foreach ($va as $product => $qty) {
            $dot += $qty * ($vb[$product] ?? 0);
        }
        $norm = sqrt(array_sum(array_map(fn ($q) => $q * $q, $va))) * sqrt(array_sum(array_map(fn ($q) => $q * $q, $vb)));
        return $norm > 0 ? $dot / $norm : null;
    }

    private function summary(Customer $customer, $stats): array
    {
        $s = $stats[$customer->id] ?? null;
        return [
            'id' => $customer->id,
            'name' => $customer->display_name,
            'is_registered' => $customer->user_id !== null,
            'aliases' => $customer->aliases->pluck('alias')->values()->all(),
            'order_count' => (int) ($s->order_count ?? 0),
            'total_paid' => round((float) ($s->total_paid ?? 0), 2),
        ];
    }

    private function pairKey(int $a, int $b): string
    {
        return min($a, $b) . '-' . max($a, $b);
    }
}

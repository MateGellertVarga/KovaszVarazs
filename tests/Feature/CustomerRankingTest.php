<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderSchedule;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Vevő-azonosítás rendelés mentésekor, összevonás és a vásárlói rangsor végpontok.
 * Migrált adatbázist feltételez; minden teszt tranzakcióban fut és visszagörgetődik.
 */
class CustomerRankingTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;
    private Product $bread;
    private Product $bun;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->makeUser('Teszt Admin', 'admin');
        $this->bread = Product::create(['name' => 'Teszt kenyér', 'price' => 5, 'category' => 'kenyér', 'is_used' => true]);
        $this->bun = Product::create(['name' => 'Teszt csiga', 'price' => 1.8, 'category' => 'péksütemény', 'is_used' => true]);
        Sanctum::actingAs($this->admin);
    }

    private function makeUser(string $name, string $role = 'user'): User
    {
        return User::create([
            'name' => $name,
            'email' => uniqid('teszt', true) . '@example.test',
            'password' => 'secret123',
            'role' => $role,
            'is_active' => true,
            'wants_reminder' => false,
        ]);
    }

    private function makeSchedule(string $date): OrderSchedule
    {
        $schedule = OrderSchedule::create(['available_date' => $date, 'user_id' => $this->admin->id]);
        foreach ([$this->bread, $this->bun] as $product) {
            $schedule->products()->attach($product->id, ['max_quantity' => 100, 'remaining_quantity' => 100]);
        }
        return $schedule;
    }

    private function postOrder(OrderSchedule $schedule, array $override = [], array $items = null)
    {
        return $this->postJson('/api/orders', array_merge([
            'customer_name' => 'Qxkiss Anna',
            'status' => 'completed',
            'is_paying' => true,
            'already_paid' => true,
            'order_schedule_id' => $schedule->id,
            'order_items' => $items ?? [['product_id' => $this->bread->id, 'quantity' => 2]],
        ], $override));
    }

    public function test_admin_orders_with_spelling_variants_get_the_same_customer(): void
    {
        $a = $this->postOrder($this->makeSchedule('2099-01-05'), ['customer_name' => 'Qxkiss Anna'])->assertCreated();
        $b = $this->postOrder($this->makeSchedule('2099-01-06'), ['customer_name' => '  qxkiss   ANNA 2'])->assertCreated();
        $c = $this->postOrder($this->makeSchedule('2099-01-07'), ['customer_name' => 'Anna Qxkiss'])->assertCreated();

        $ids = Order::whereIn('id', [$a->json('id'), $b->json('id'), $c->json('id')])->pluck('customer_id')->unique();
        $this->assertCount(1, $ids);
        $this->assertNotNull($ids->first());
        $this->assertSame('Qxkiss Anna', Customer::find($ids->first())->name);
        // a kliensek felé a beírt név változatlan (a széleken lévő szóközt a Laravel TrimStrings levágja)
        $this->assertSame('qxkiss   ANNA 2', $b->json('customer_name'));
    }

    public function test_cash_register_orders_are_anonymous(): void
    {
        $response = $this->postOrder($this->makeSchedule('2099-01-05'), ['customer_name' => '#48213'])->assertCreated();
        $this->assertNull(Order::find($response->json('id'))->customer_id);
    }

    public function test_registered_user_and_admin_typed_same_name_are_one_customer(): void
    {
        $user = $this->makeUser('Qxteszt Elek');
        $schedule = $this->makeSchedule('2099-01-05');

        $adminOrder = $this->postOrder($schedule, ['customer_name' => 'Qxteszt Elek'])->assertCreated();

        Sanctum::actingAs($user);
        $userOrder = $this->postOrder($this->makeSchedule('2099-01-06'), ['customer_name' => null, 'status' => 'pending'])
            ->assertCreated();

        $customerId = Order::find($userOrder->json('id'))->customer_id;
        $this->assertSame($customerId, Order::find($adminOrder->json('id'))->customer_id);
        $this->assertSame($user->id, Customer::find($customerId)->user_id);
    }

    public function test_renaming_order_reassigns_customer(): void
    {
        $response = $this->postOrder($this->makeSchedule('2099-01-05'), ['customer_name' => 'Qxnagy Péter'])->assertCreated();
        $before = Order::find($response->json('id'))->customer_id;

        $this->putJson('/api/orders/' . $response->json('id'), ['customer_name' => 'Qxszabó Éva'])->assertOk();

        $after = Order::find($response->json('id'))->customer_id;
        $this->assertNotSame($before, $after);
        $this->assertSame('Qxszabó Éva', Customer::find($after)->name);
    }

    public function test_yearly_top_ranks_by_paid_amount_and_excludes_unpaid_and_anonymous(): void
    {
        $s1 = $this->makeSchedule('2099-03-01');
        $s2 = $this->makeSchedule('2099-03-02');
        // Qxkiss Anna: 2 rendelés, 2*5 + 3*5 = 25 €, 5 db
        $this->postOrder($s1, ['customer_name' => 'Qxkiss Anna'])->assertCreated();
        $this->postOrder($s2, ['customer_name' => 'Qxkiss Anna'], [['product_id' => $this->bread->id, 'quantity' => 3]])->assertCreated();
        // Qxtóth Ádám: 1 rendelés, 20 csiga * 1.8 = 36 €, 20 db -> első
        $this->postOrder($s1, ['customer_name' => 'Qxtóth Ádám'], [['product_id' => $this->bun->id, 'quantity' => 20]])->assertCreated();
        // nem fizetős, nem teljesített, névtelen -> kimarad
        $this->postOrder($s1, ['customer_name' => 'Qxingyen Ica', 'is_paying' => false])->assertCreated();
        $this->postOrder($s1, ['customer_name' => 'Qxfüggő Feri', 'status' => 'pending'])->assertCreated();
        $this->postOrder($s1, ['customer_name' => '#11111'])->assertCreated();

        $response = $this->getJson('/api/statistics/yearlyTop?year=2099')->assertOk();
        $customers = $response->json('customers');

        $this->assertSame(['Qxtóth Ádám', 'Qxkiss Anna'], array_column($customers, 'name'));
        $this->assertEquals(36.0, $customers[0]['total_paid']);
        $this->assertSame(20, $customers[0]['total_quantity']);
        $this->assertSame(1, $customers[0]['order_count']);
        $this->assertEquals(25.0, $customers[1]['total_paid']);
        $this->assertSame(5, $customers[1]['total_quantity']);
        $this->assertSame(2, $customers[1]['order_count']);

        $monthly = $this->getJson('/api/statistics/monthlyTop?month=2099-03')->assertOk()->json('customers');
        $this->assertSame(array_column($customers, 'name'), array_column($monthly, 'name'));
        $this->assertSame([], $this->getJson('/api/statistics/monthlyTop?month=2099-04')->assertOk()->json('customers'));
    }

    public function test_top_endpoints_validate_input_and_require_admin(): void
    {
        $this->getJson('/api/statistics/yearlyTop')->assertStatus(400);
        $this->getJson('/api/statistics/yearlyTop?year=26')->assertStatus(400);
        $this->getJson('/api/statistics/monthlyTop?month=2099-13')->assertStatus(400);

        Sanctum::actingAs($this->makeUser('Sima User'));
        $this->getJson('/api/statistics/yearlyTop?year=2099')->assertStatus(401);
        $this->getJson('/api/customers')->assertStatus(401);
    }

    public function test_merge_moves_orders_and_aliases_and_updates_ranking(): void
    {
        $s = $this->makeSchedule('2099-05-01');
        $this->postOrder($s, ['customer_name' => 'Qxszabó Dóri'])->assertCreated();
        $this->postOrder($s, ['customer_name' => 'Qxszabó Dóra'])->assertCreated();

        $dori = Customer::where('name', 'Qxszabó Dóri')->firstOrFail();
        $dora = Customer::where('name', 'Qxszabó Dóra')->firstOrFail();

        $duplicates = $this->getJson('/api/customers/duplicates')->assertOk()->json();
        $pairIds = array_map(fn ($d) => collect($d['customers'])->pluck('id')->sort()->values()->all(), $duplicates);
        $this->assertContains(collect([$dori->id, $dora->id])->sort()->values()->all(), $pairIds);

        $this->postJson("/api/customers/{$dori->id}/merge", ['source_ids' => [$dora->id]])
            ->assertOk()
            ->assertJsonPath('order_count', 2);
        $this->assertNull(Customer::find($dora->id));

        $top = $this->getJson('/api/statistics/yearlyTop?year=2099')->json('customers');
        $this->assertCount(1, $top);
        $this->assertSame('Qxszabó Dóri', $top[0]['name']);
        $this->assertSame(2, $top[0]['order_count']);

        // egy újonnan beírt "Qxszabó Dóra" már az összevont vevőhöz kerül
        $new = $this->postOrder($this->makeSchedule('2099-05-02'), ['customer_name' => 'Qxszabó Dóra'])->assertCreated();
        $this->assertSame($dori->id, Order::find($new->json('id'))->customer_id);
    }

    public function test_detach_alias_splits_wrong_merge(): void
    {
        $s = $this->makeSchedule('2099-06-01');
        $this->postOrder($s, ['customer_name' => 'Qxzuzana'])->assertCreated();
        $this->postOrder($s, ['customer_name' => 'Qxplavcová'])->assertCreated();
        $zuzana = Customer::where('name', 'Qxzuzana')->firstOrFail();
        $plavcova = Customer::where('name', 'Qxplavcová')->firstOrFail();
        $this->postJson("/api/customers/{$plavcova->id}/merge", ['source_ids' => [$zuzana->id]])->assertOk();

        $alias = $plavcova->aliases()->where('alias', 'Qxzuzana')->firstOrFail();
        $response = $this->postJson("/api/customers/{$plavcova->id}/aliases/{$alias->id}/detach")->assertOk();

        $this->assertSame(1, $response->json('customer.order_count'));
        $this->assertSame(1, $response->json('new_customer.order_count'));
        $this->assertSame('Qxzuzana', $response->json('new_customer.name'));
    }

    public function test_mark_distinct_hides_suggestion_and_two_users_cannot_be_merged(): void
    {
        $s = $this->makeSchedule('2099-07-01');
        $this->postOrder($s, ['customer_name' => 'Qxbenkó Dóri'])->assertCreated();
        $this->postOrder($s, ['customer_name' => 'Qxbenkó Dóra'])->assertCreated();
        $a = Customer::where('name', 'Qxbenkó Dóri')->firstOrFail();
        $b = Customer::where('name', 'Qxbenkó Dóra')->firstOrFail();

        $this->postJson('/api/customers/distinct', ['customer_ids' => [$a->id, $b->id]])->assertOk();
        $pairs = collect($this->getJson('/api/customers/duplicates')->json())
            ->map(fn ($d) => collect($d['customers'])->pluck('id')->sort()->values()->all());
        $this->assertNotContains(collect([$a->id, $b->id])->sort()->values()->all(), $pairs->all());

        $u1 = app(\App\Services\CustomerResolver::class)->forUser($this->makeUser('Qxelső Felhasználó'));
        $u2 = app(\App\Services\CustomerResolver::class)->forUser($this->makeUser('Qxmásodik Felhasználó'));
        $this->postJson("/api/customers/{$u1->id}/merge", ['source_ids' => [$u2->id]])->assertStatus(422);
    }

    public function test_customer_search(): void
    {
        $s = $this->makeSchedule('2099-08-01');
        $this->postOrder($s, ['customer_name' => 'Qxradvanská Éva'])->assertCreated();

        $found = $this->getJson('/api/customers?search=qxradvanska')->assertOk()->json();
        $this->assertContains('Qxradvanská Éva', array_column($found, 'name'));
        $this->assertSame([], $this->getJson('/api/customers?search=nincsilyennev')->json());
    }

    public function test_seed_generated_orders_get_customer(): void
    {
        $this->postOrder($this->makeSchedule('2099-09-01'), ['customer_name' => 'Qxheti Hedvig'])->assertCreated();
        $customerId = Customer::where('name', 'Qxheti Hedvig')->value('id');

        $seedId = DB::table('order_seeds')->insertGetId(['day' => 4]); // csütörtök
        $seedOrderId = DB::table('seed_orders')->insertGetId(['order_seed_id' => $seedId, 'customer_name' => 'qxheti hedvig', 'is_paying' => true]);
        DB::table('seed_order_items')->insert(['seed_order_id' => $seedOrderId, 'product_id' => $this->bread->id, 'product_name' => 'Teszt kenyér', 'quantity' => 1]);

        $this->postJson('/api/orderSchedules', [
            'user_id' => $this->admin->id,
            'available_date' => '2099-09-03', // csütörtök
            'note' => null,
            'products' => [['id' => $this->bread->id, 'max_quantity' => 50]],
        ])->assertSuccessful();

        $order = Order::whereHas('orderSchedule', fn ($q) => $q->whereDate('available_date', '2099-09-03'))->firstOrFail();
        $this->assertSame($customerId, $order->customer_id);
    }
}

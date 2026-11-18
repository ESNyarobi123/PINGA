<?php

use App\Livewire\Admin\Malipo;
use App\Livewire\Admin\Subscriptions;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\User;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

function missingLedgerPlan(int $price = 5000): SubscriptionPlan
{
    return SubscriptionPlan::query()->firstOrCreate(
        ['slug' => 'no-ledger-plan'],
        [
            'name' => 'No Ledger Plan',
            'name_en' => 'No Ledger Plan',
            'price' => $price,
            'duration_days' => 30,
            'features' => [],
            'is_active' => true,
            'sort_order' => 1,
        ]
    );
}

function missingLedgerSubscription(User $winga, int $amount = 5000): Subscription
{
    $plan = missingLedgerPlan($amount);

    return Subscription::create([
        'user_id' => $winga->id,
        'subscription_plan_id' => $plan->id,
        'plan' => 'basic',
        'plan_slug' => $plan->slug,
        'amount_paid' => $amount,
        'starts_at' => now(),
        'expires_at' => now()->addDays(30),
        'status' => 'active',
        'payment_status' => 'completed',
        'payment_method' => 'wallet',
        'payment_reference' => 'wallet-sub-'.$winga->id.'-'.now()->timestamp,
    ]);
}

test('the ledger helpers report honestly when the table is missing', function () {
    expect(\App\Models\SubscriptionPayment::tableReady())->toBeTrue()
        ->and(\App\Models\SubscriptionPayment::ledgerReady())->toBeFalse();

    Schema::dropIfExists('subscription_payments');

    expect(\App\Models\SubscriptionPayment::tableReady())->toBeFalse()
        ->and(\App\Models\SubscriptionPayment::ledgerReady())->toBeFalse();
});

test('the admin payments page renders when subscription_payments has not been migrated', function () {
    Schema::dropIfExists('subscription_payments');

    $admin = User::factory()->create(['role' => 'admin']);
    $winga = User::factory()->create(['role' => 'winga']);
    missingLedgerSubscription($winga, 5000);

    Livewire::actingAs($admin)
        ->test(Malipo::class)
        ->assertStatus(200);
});

test('the admin subscriptions page renders when subscription_payments has not been migrated', function () {
    Schema::dropIfExists('subscription_payments');

    $admin = User::factory()->create(['role' => 'admin']);
    $winga = User::factory()->create(['role' => 'winga']);
    missingLedgerSubscription($winga, 7000);

    Livewire::actingAs($admin)
        ->test(Subscriptions::class)
        ->assertStatus(200);
});

test('revenue falls back to amount_paid when the ledger table is missing', function () {
    Schema::dropIfExists('subscription_payments');

    $admin = User::factory()->create(['role' => 'admin']);
    $winga = User::factory()->create(['role' => 'winga']);

    missingLedgerSubscription($winga, 5000);
    missingLedgerSubscription(User::factory()->create(['role' => 'winga']), 7000);

    $malipo = Livewire::actingAs($admin)->test(Malipo::class)->instance();

    expect($malipo->subscriptionRevenue)->toBe(12000.0)
        ->and($malipo->totalRevenue)->toBe(12000.0)
        ->and($malipo->monthlyRevenue)->toBe(12000.0);

    $stats = Livewire::actingAs($admin)->test(Subscriptions::class)->viewData('stats');

    expect($stats['revenue_total'])->toBe(12000.0)
        ->and($stats['revenue_month'])->toBe(12000.0);
});

test('the monthly per-plan total falls back to amount_paid without the ledger', function () {
    Schema::dropIfExists('subscription_payments');

    $admin = User::factory()->create(['role' => 'admin']);
    $winga = User::factory()->create(['role' => 'winga']);
    missingLedgerSubscription($winga, 5000);

    $malipo = Livewire::actingAs($admin)->test(Malipo::class)->instance();

    expect($malipo->subscriptionMonthlyTotalByPlan('no-ledger-plan'))->toBe(5000.0);
});

test('paying a subscription by wallet still works when the ledger table is missing', function () {
    Schema::dropIfExists('subscription_payments');

    $winga = User::factory()->create(['role' => 'winga', 'wallet_balance' => 20000]);
    $plan = missingLedgerPlan();

    Livewire::actingAs($winga)
        ->test(\App\Livewire\Winga\Subscription::class)
        ->set('paymentMethod', 'wallet')
        ->call('selectPlan', $plan->id)
        ->call('pay')
        ->assertStatus(200);

    expect((float) $winga->fresh()->wallet_balance)->toBe(15000.0)
        ->and(Subscription::where('user_id', $winga->id)->where('status', 'active')->exists())->toBeTrue();
});

<?php

use App\Livewire\Admin\Malipo;
use App\Livewire\Admin\Settings;
use App\Models\PlatformSetting;
use App\Models\Setting;
use App\Models\User;
use App\Services\SettingsService;
use Livewire\Livewire;

test('financial settings persist and update the commission payments use', function () {
    $admin = User::factory()->create(['role' => 'admin']);

    Livewire::actingAs($admin)
        ->test(Settings::class)
        ->set('activeCategory', 'financial')
        ->set('settings.commission_rate', 7.5)
        ->set('settings.withdrawal_fee_rate', 3.5)
        ->set('settings.min_withdrawal_amount', 2500)
        ->set('settings.max_withdrawal_amount', 800000)
        ->set('settings.auto_approve_withdrawals', true)
        ->call('saveSettings')
        ->assertHasNoErrors();

    expect(SettingsService::commissionRate())->toBe(7.5)
        ->and(PlatformSetting::where('key', 'platform_commission_rate')->value('group'))->toBe('payment')
        ->and(SettingsService::minWithdrawalAmount())->toBe(2500)
        ->and(SettingsService::maxWithdrawalDaily())->toBe(800000)
        ->and(Setting::where('key', 'withdrawal_fee_rate')->value('value'))->toBe('3.5')
        ->and(Setting::get('auto_approve_withdrawals'))->toBeTrue();

    Livewire::actingAs($admin)
        ->test(Settings::class)
        ->assertSet('settings.commission_rate', 7.5)
        ->assertSet('settings.withdrawal_fee_rate', 3.5)
        ->assertSet('settings.min_withdrawal_amount', 2500)
        ->assertSet('settings.max_withdrawal_amount', 800000)
        ->assertSet('settings.auto_approve_withdrawals', true);
});

test('an invalid commission rate is rejected and the stored rate stays unchanged', function () {
    $admin = User::factory()->create(['role' => 'admin']);

    Livewire::actingAs($admin)
        ->test(Settings::class)
        ->set('activeCategory', 'financial')
        ->set('settings.commission_rate', 150)
        ->call('saveSettings')
        ->assertHasErrors(['settings.commission_rate']);

    SettingsService::clearCache();

    expect(SettingsService::commissionRate())->toBe(10.0);
});

test('a rejected save raises a loud error toast', function () {
    $admin = User::factory()->create(['role' => 'admin']);

    Livewire::actingAs($admin)
        ->test(Settings::class)
        ->set('activeCategory', 'financial')
        ->set('settings.commission_rate', 150)
        ->call('saveSettings')
        ->assertHasErrors(['settings.commission_rate'])
        ->assertDispatched('toast', type: 'error');
});

test('commission and withdrawal amounts typed with commas still save', function () {
    $admin = User::factory()->create(['role' => 'admin']);

    Livewire::actingAs($admin)
        ->test(Settings::class)
        ->set('activeCategory', 'financial')
        ->set('settings.commission_rate', '12,5')
        ->set('settings.min_withdrawal_amount', '10,000')
        ->set('settings.max_withdrawal_amount', '1,000,000')
        ->call('saveSettings')
        ->assertHasNoErrors();

    SettingsService::clearCache();

    expect(SettingsService::commissionRate())->toBe(12.5)
        ->and(SettingsService::minWithdrawalAmount())->toBe(10000)
        ->and(SettingsService::maxWithdrawalDaily())->toBe(1000000)
        ->and(Setting::where('key', 'commission_rate')->value('value'))->toBe('12.5');

    Livewire::actingAs($admin)
        ->test(Settings::class)
        ->assertSet('settings.commission_rate', 12.5)
        ->assertSet('settings.min_withdrawal_amount', 10000)
        ->assertSet('settings.max_withdrawal_amount', 1000000);
});

test('non numeric commission input is rejected with a visible error instead of vanishing', function () {
    $admin = User::factory()->create(['role' => 'admin']);

    Livewire::actingAs($admin)
        ->test(Settings::class)
        ->set('activeCategory', 'financial')
        ->set('settings.commission_rate', 'abc')
        ->call('saveSettings')
        ->assertHasErrors(['settings.commission_rate']);

    SettingsService::clearCache();

    expect(SettingsService::commissionRate())->toBe(10.0);
});

test('saving another settings tab is not blocked by unrelated fields', function () {
    $admin = User::factory()->create(['role' => 'admin']);

    Livewire::actingAs($admin)
        ->test(Settings::class)
        ->set('activeCategory', 'general')
        ->set('settings.site_name', 'Winga Test')
        ->set('settings.site_email', 'admin@winga.test')
        ->call('saveSettings')
        ->assertHasNoErrors();

    expect(Setting::where('key', 'site_name')->value('value'))->toBe('Winga Test');

    Livewire::actingAs($admin)
        ->test(Settings::class)
        ->assertSet('settings.site_name', 'Winga Test');
});

test('payment settings page saves the same commission the rest of the app reads', function () {
    $admin = User::factory()->create(['role' => 'admin']);

    Livewire::actingAs($admin)
        ->test(Malipo::class)
        ->set('commissionRate', '8.5')
        ->call('saveSettings')
        ->assertHasNoErrors();

    expect(SettingsService::commissionRate())->toBe(8.5)
        ->and(SettingsService::getPlanPrice('msingi'))->toBe(15000);

    Livewire::actingAs($admin)
        ->test(Malipo::class)
        ->assertSet('commissionRate', '8.5');

    Livewire::actingAs($admin)
        ->test(Settings::class)
        ->assertSet('settings.commission_rate', 8.5);
});

test('payment settings accept comma typed amounts', function () {
    $admin = User::factory()->create(['role' => 'admin']);

    Livewire::actingAs($admin)
        ->test(Malipo::class)
        ->set('commissionRate', '9,5')
        ->set('minWithdrawal', '10,000')
        ->set('maxWithdrawalDaily', '2,000,000')
        ->call('saveSettings')
        ->assertHasNoErrors();

    SettingsService::clearCache();

    expect(SettingsService::commissionRate())->toBe(9.5)
        ->and(SettingsService::minWithdrawalAmount())->toBe(10000)
        ->and(SettingsService::maxWithdrawalDaily())->toBe(2000000);

    Livewire::actingAs($admin)
        ->test(Malipo::class)
        ->assertSet('commissionRate', '9.5')
        ->assertSet('minWithdrawal', '10000');
});

<?php

namespace App\Livewire\Admin;

use App\Models\Payment;
use App\Models\Subscription;
use App\Models\SubscriptionPayment;
use App\Models\Transaction;
use App\Models\User;
use App\Models\WithdrawalRequest;
use App\Notifications\WingaNotification;
use App\Services\SettingsService;
use App\Services\WithdrawalService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Livewire\WithPagination;

class Malipo extends Component
{
    use WithPagination;

    public string $activeTab = 'transactions';

    public string $search = '';

    public string $filterType = '';

    public string $filterStatus = '';

    public string $filterMethod = '';

    public string $dateFrom = '';

    public string $dateTo = '';

    public string $amountMin = '';

    public string $amountMax = '';

    // Settings
    public string $commissionRate = '';

    public string $minWithdrawal = '';

    public string $maxWithdrawalDaily = '';

    public string $minDeposit = '';

    public string $autoReleaseDays = '';

    public string $payoutDelayHours = '';

    public array $subscriptionPrices = [
        'msingi' => '',
        'kawaida' => '',
        'bora' => '',
    ];

    protected $queryString = [
        'activeTab' => ['except' => 'transactions'],
        'search' => ['except' => ''],
        'filterType' => ['except' => ''],
        'filterStatus' => ['except' => ''],
        'filterMethod' => ['except' => ''],
    ];

    private const TABS = ['transactions', 'escrow', 'withdrawals', 'subscriptions', 'settings'];

    public function mount(): void
    {
        $this->dateFrom = now()->subDays(30)->format('Y-m-d');
        $this->dateTo = now()->format('Y-m-d');
        $this->loadSettings();

        if (! in_array($this->activeTab, self::TABS, true)) {
            $this->activeTab = 'transactions';
        }
    }

    public function setActiveTab(string $tab): void
    {
        if (! in_array($tab, self::TABS, true)) {
            return;
        }

        $this->activeTab = $tab;
        $this->resetPage();
    }

    private function loadSettings(): void
    {
        $this->commissionRate = $this->paymentSetting('platform_commission_rate', 10);
        $this->minWithdrawal = $this->paymentSetting('min_withdrawal_amount', 5000);
        $this->maxWithdrawalDaily = $this->paymentSetting('max_withdrawal_daily', 1000000);
        $this->minDeposit = $this->paymentSetting('min_deposit_amount', 1000);
        $this->autoReleaseDays = $this->paymentSetting('escrow_auto_release_days', 7);
        $this->payoutDelayHours = $this->paymentSetting('auto_payout_delay_hours', 24);

        $this->subscriptionPrices = [
            'msingi' => $this->paymentSetting('msingi_price', 15000),
            'kawaida' => $this->paymentSetting('kawaida_price', 45000),
            'bora' => $this->paymentSetting('bora_price', 120000),
        ];
    }

    private function paymentSetting(string $key, mixed $default): string
    {
        $value = SettingsService::get($key, $default);

        return is_numeric($value) ? (string) $value : (string) $default;
    }

    /**
     * Normalise human-typed numbers ("1,000,000" → "1000000", "9,5" → "9.5")
     * before validation, so a comma never silently empties a field or fails
     * a save.
     */
    private function normalizeNumericInputs(): void
    {
        foreach (['commissionRate', 'minWithdrawal', 'maxWithdrawalDaily', 'minDeposit', 'autoReleaseDays', 'payoutDelayHours'] as $property) {
            $this->{$property} = $this->normalizeNumeric($this->{$property});
        }

        foreach (array_keys($this->subscriptionPrices) as $plan) {
            $this->subscriptionPrices[$plan] = $this->normalizeNumeric($this->subscriptionPrices[$plan]);
        }
    }

    private function normalizeNumeric(mixed $value): string
    {
        $value = trim((string) $value);

        if ($value === '') {
            return '';
        }

        $value = preg_replace('/(\d),(?=\d{3}(\D|$))/', '$1', $value);

        return str_replace(',', '.', $value);
    }

    public function saveSettings(): void
    {
        $this->normalizeNumericInputs();

        try {
            $this->validate([
                'commissionRate' => 'required|numeric|min:0|max:100',
                'minWithdrawal' => 'required|numeric|min:0',
                'maxWithdrawalDaily' => 'required|numeric|min:0',
                'minDeposit' => 'required|numeric|min:0',
                'autoReleaseDays' => 'required|integer|min:0',
                'payoutDelayHours' => 'required|integer|min:0',
                'subscriptionPrices.msingi' => 'required|numeric|min:0',
                'subscriptionPrices.kawaida' => 'required|numeric|min:0',
                'subscriptionPrices.bora' => 'required|numeric|min:0',
            ]);
        } catch (ValidationException $e) {
            $this->dispatch('toast', message: __('messages.admin_malipo.settings_save_failed'), type: 'error');

            throw $e;
        }

        try {
            $adminId = auth()->id();
            SettingsService::set('platform_commission_rate', (float) $this->commissionRate, 'float', 'payment', $adminId);
            SettingsService::set('min_withdrawal_amount', (int) $this->minWithdrawal, 'integer', 'payment', $adminId);
            SettingsService::set('max_withdrawal_daily', (int) $this->maxWithdrawalDaily, 'integer', 'payment', $adminId);
            SettingsService::set('min_deposit_amount', (int) $this->minDeposit, 'integer', 'payment', $adminId);
            SettingsService::set('escrow_auto_release_days', (int) $this->autoReleaseDays, 'integer', 'payment', $adminId);
            SettingsService::set('auto_payout_delay_hours', (int) $this->payoutDelayHours, 'integer', 'payment', $adminId);

            SettingsService::set('msingi_price', (int) ($this->subscriptionPrices['msingi'] ?? 0), 'integer', 'subscription', $adminId);
            SettingsService::set('kawaida_price', (int) ($this->subscriptionPrices['kawaida'] ?? 0), 'integer', 'subscription', $adminId);
            SettingsService::set('bora_price', (int) ($this->subscriptionPrices['bora'] ?? 0), 'integer', 'subscription', $adminId);

            $this->logAdminAction('update_payment_settings', null, [
                'new' => [
                    'commission_rate' => $this->commissionRate,
                    'min_withdrawal' => $this->minWithdrawal,
                    'subscription_prices' => $this->subscriptionPrices,
                ],
            ]);

            $this->loadSettings();

            $this->dispatch('toast', message: __('messages.admin_malipo.settings_saved'), type: 'success');
        } catch (\Throwable $e) {
            report($e);
            $this->dispatch('toast', message: __('messages.admin_malipo.settings_save_failed'), type: 'error');
        }
    }

    public function testSnippeConnection(): void
    {
        $key = (string) config('services.snippe.key', '');
        $baseUrl = rtrim((string) config('services.snippe.url', 'https://api.snippe.sh'), '/');

        if ($key === '') {
            $this->dispatch('toast', message: __('messages.admin_malipo.snippe_no_key'), type: 'error');

            return;
        }

        try {
            $response = Http::timeout(12)
                ->withHeaders([
                    'Authorization' => 'Bearer '.$key,
                    'Accept' => 'application/json',
                ])
                ->get($baseUrl.'/v1/payments', ['limit' => 1]);

            if ($response->successful()) {
                $this->dispatch('toast', message: __('messages.admin_malipo.snippe_ok'), type: 'success');

                return;
            }

            if ($response->status() === 401 || $response->status() === 403) {
                $this->dispatch('toast', message: __('messages.admin_malipo.snippe_auth_failed'), type: 'error');

                return;
            }

            $this->dispatch('toast', message: __('messages.admin_malipo.snippe_http', ['status' => $response->status()]), type: 'warning');
        } catch (\Throwable $e) {
            report($e);
            $this->dispatch('toast', message: __('messages.admin_malipo.snippe_unreachable'), type: 'error');
        }
    }

    private function getTransactionsQuery()
    {
        return Payment::query()
            ->with(['employer', 'worker', 'job', 'serviceRequest.service'])
            ->when($this->search, fn ($query) => $query
                ->where(function ($q) {
                    $q->where('payment_reference', 'like', '%'.$this->search.'%')
                        ->orWhereHas('employer', fn ($sub) => $sub->where('name', 'like', '%'.$this->search.'%'))
                        ->orWhereHas('worker', fn ($sub) => $sub->where('name', 'like', '%'.$this->search.'%'))
                        ->orWhereHas('job', fn ($sub) => $sub->where('title', 'like', '%'.$this->search.'%'))
                        ->orWhereHas('serviceRequest.service', fn ($sub) => $sub->where('title', 'like', '%'.$this->search.'%'));
                })
            )
            ->when($this->filterType === 'job', fn ($query) => $query->whereNotNull('job_id'))
            ->when($this->filterType === 'service', fn ($query) => $query->whereNotNull('service_request_id'))
            ->when($this->filterType && ! in_array($this->filterType, ['job', 'service']), fn ($query) => $query->where('status', $this->filterType))
            ->when($this->filterStatus, fn ($query) => $query->where('status', $this->filterStatus))
            ->when($this->filterMethod, fn ($query) => $query->where('payment_method', $this->filterMethod))
            ->when($this->dateFrom, fn ($query) => $query->whereDate('created_at', '>=', $this->dateFrom))
            ->when($this->dateTo, fn ($query) => $query->whereDate('created_at', '<=', $this->dateTo))
            ->when($this->amountMin, fn ($query) => $query->where('amount', '>=', $this->amountMin))
            ->when($this->amountMax, fn ($query) => $query->where('amount', '<=', $this->amountMax))
            ->latest('created_at');
    }

    private function getEscrowQuery()
    {
        return Payment::query()
            ->where('status', 'escrowed')
            ->with(['employer', 'worker', 'job.employer', 'job.hiredWorker'])
            ->when($this->dateFrom, fn ($query) => $query->whereDate('created_at', '>=', $this->dateFrom))
            ->when($this->dateTo, fn ($query) => $query->whereDate('created_at', '<=', $this->dateTo))
            ->latest('created_at');
    }

    private function getWithdrawalsQuery()
    {
        return WithdrawalRequest::query()
            ->with(['user'])
            ->when($this->search, fn ($query) => $query
                ->where(function ($q) {
                    $q->where('reference', 'like', '%'.$this->search.'%')
                        ->orWhereHas('user', fn ($sub) => $sub->where('name', 'like', '%'.$this->search.'%'));
                })
            )
            ->when($this->dateFrom, fn ($query) => $query->whereDate('created_at', '>=', $this->dateFrom))
            ->when($this->dateTo, fn ($query) => $query->whereDate('created_at', '<=', $this->dateTo))
            ->latest('created_at');
    }

    private function getSubscriptionsQuery()
    {
        return Subscription::query()
            ->with(['user', 'subscriptionPlan'])
            ->when($this->dateFrom, fn ($query) => $query->whereDate('created_at', '>=', $this->dateFrom))
            ->when($this->dateTo, fn ($query) => $query->whereDate('created_at', '<=', $this->dateTo))
            ->latest('created_at');
    }

    public function getTransactionsProperty()
    {
        return $this->getTransactionsQuery()->paginate(25);
    }

    public function getEscrowsProperty()
    {
        return $this->getEscrowQuery()->paginate(25);
    }

    public function getWithdrawalsProperty()
    {
        return $this->getWithdrawalsQuery()->paginate(25);
    }

    public function getSubscriptionsProperty()
    {
        return $this->getSubscriptionsQuery()->paginate(25);
    }

    // Stats
    /**
     * Platform commission from released jobs/services plus 100% of subscription payments.
     */
    public function getTotalRevenueProperty(): float
    {
        return $this->commissionRevenue() + $this->subscriptionRevenue();
    }

    public function getCommissionRevenueProperty(): float
    {
        return $this->commissionRevenue();
    }

    public function getSubscriptionRevenueProperty(): float
    {
        return $this->subscriptionRevenue();
    }

    public function getMonthlyRevenueProperty(): float
    {
        $startOfMonth = now()->startOfMonth();

        return Payment::where('status', 'released')
            ->where('escrow_released_at', '>=', $startOfMonth)
            ->sum('platform_fee')
            + $this->subscriptionRevenueBetween($startOfMonth, now());
    }

    public function getTodayRevenueProperty(): float
    {
        return Payment::where('status', 'released')
            ->whereDate('escrow_released_at', today())
            ->sum('platform_fee')
            + $this->subscriptionRevenueBetween(today()->startOfDay(), today()->endOfDay());
    }

    public function getYesterdayRevenueProperty(): float
    {
        $yesterday = now()->subDay()->startOfDay();

        return Payment::where('status', 'released')
            ->whereDate('escrow_released_at', $yesterday)
            ->sum('platform_fee')
            + $this->subscriptionRevenueBetween($yesterday, $yesterday->copy()->endOfDay());
    }

    private function commissionRevenue(): float
    {
        return (float) Payment::where('status', 'released')->sum('platform_fee');
    }

    private function subscriptionRevenue(): float
    {
        $ledger = SubscriptionPayment::tableReady()
            ? (float) SubscriptionPayment::query()->sum('amount')
            : 0.0;

        if ($ledger > 0) {
            return $ledger;
        }

        return (float) Subscription::query()
            ->whereIn('status', ['active', 'expired'])
            ->where('payment_status', 'completed')
            ->sum('amount_paid');
    }

    private function subscriptionRevenueBetween(\Carbon\CarbonInterface $from, \Carbon\CarbonInterface $to): float
    {
        $ledger = SubscriptionPayment::tableReady()
            ? (float) SubscriptionPayment::query()
                ->whereBetween('paid_at', [$from, $to])
                ->sum('amount')
            : 0.0;

        if ($ledger > 0) {
            return $ledger;
        }

        // Legacy fallback: subscriptions without ledger rows (or no ledger table yet).
        return (float) Subscription::query()
            ->whereIn('status', ['active', 'expired'])
            ->where('payment_status', 'completed')
            ->whereBetween('created_at', [$from, $to])
            ->sum('amount_paid');
    }

    public function getCurrentEscrowBalanceProperty(): float
    {
        return Payment::where('status', 'escrowed')
            ->sum('amount');
    }

    public function getTotalPaidToWorkersProperty(): float
    {
        return Payment::where('status', 'released')
            ->sum('worker_amount');
    }

    public function getTotalRefundsProperty(): float
    {
        return Payment::where('status', 'refunded')
            ->sum('amount');
    }

    public function getFailedWithdrawalsCountProperty(): int
    {
        return WithdrawalRequest::where('payout_status', 'failed')->count();
    }

    public function getFailedWithdrawalsAmountProperty(): float
    {
        return WithdrawalRequest::where('payout_status', 'failed')->sum('amount');
    }

    // Actions
    public function releaseEscrow(int $paymentId): void
    {
        $payment = Payment::with(['job', 'serviceRequest.service', 'worker'])->findOrFail($paymentId);

        if ($payment->status !== 'escrowed') {
            $this->dispatch('toast', message: 'Invalid escrow payment', type: 'error');

            return;
        }

        $released = $payment->releaseToWorkerWallet();

        if ($released === null) {
            $this->dispatch('toast', message: 'Invalid escrow payment', type: 'error');

            return;
        }

        $this->logAdminAction('release_escrow', $payment, [
            'amount' => $released,
        ]);

        $this->dispatch('toast', message: 'Escrow released successfully', type: 'success');
    }

    public function refundEscrow(int $paymentId): void
    {
        $payment = Payment::with(['job', 'serviceRequest.service', 'employer'])->findOrFail($paymentId);

        if ($payment->status !== 'escrowed') {
            $this->dispatch('toast', message: 'Invalid escrow payment', type: 'error');

            return;
        }

        $refunded = $payment->refundToClientWallet();

        if ($refunded === null) {
            $this->dispatch('toast', message: 'Invalid escrow payment', type: 'error');

            return;
        }

        $employer = $payment->employer;
        if ($employer) {
            $employer->notify(new WingaNotification(
                title: 'Pesa imerudishwa kwenye wallet',
                message: 'TZS '.number_format($refunded).' ya escrow imerudishwa kwenye salio lako.',
                icon: 'banknotes',
                color: 'green',
                action_url: route('mteja.wallet'),
                action_label: 'Angalia Wallet',
            ));
        }

        $this->logAdminAction('refund_escrow', $payment, [
            'amount' => $refunded,
        ]);

        $this->dispatch('toast', message: 'Pesa imerudishwa kwa mteja', type: 'success');
    }

    /**
     * Return the escrowed amount to the client who paid. Skips if a credit for this payment already exists.
     */
    public function creditEscrowRefund(Payment $payment): float
    {
        $employer = $payment->employer ?? User::query()->find($payment->employer_id);
        $amount = (float) $payment->amount;

        $debit = Transaction::query()
            ->where('payment_id', $payment->id)
            ->where('type', 'debit')
            ->first();

        if ($debit) {
            $amount = (float) $debit->amount;
        }

        $alreadyCredited = Transaction::query()
            ->where('payment_id', $payment->id)
            ->where('type', 'credit')
            ->where('user_id', $payment->employer_id)
            ->exists();

        if ($employer && ! $alreadyCredited && $amount > 0) {
            $employer->increment('wallet_balance', $amount);

            Transaction::create([
                'user_id' => $employer->id,
                'payment_id' => $payment->id,
                'type' => 'credit',
                'amount' => $amount,
                'description' => 'Rudisho la escrow: '.$payment->escrowItemLabel(),
                'balance_after' => $employer->fresh()->wallet_balance,
                'status' => 'completed',
            ]);
        }

        return $amount;
    }

    public function retryWithdrawal(int $withdrawalId): void
    {
        $withdrawal = WithdrawalRequest::findOrFail($withdrawalId);

        $result = app(WithdrawalService::class)->retry($withdrawal);

        if ($result['success']) {
            $withdrawal->refresh();

            $this->logAdminAction('retry_withdrawal', $withdrawal, [
                'amount' => $withdrawal->amount,
                'reference' => $result['reference'] ?? null,
            ]);

            $this->dispatch('toast', message: 'Withdrawal retry initiated', type: 'success');
        } else {
            $this->dispatch('toast', message: 'Retry failed: '.($result['error'] ?? 'Unknown error'), type: 'error');
        }
    }

    public function cancelWithdrawal(int $withdrawalId): void
    {
        $withdrawal = WithdrawalRequest::findOrFail($withdrawalId);

        if (in_array($withdrawal->status, ['rejected', 'refunded'], true)) {
            $this->dispatch('toast', message: 'Withdrawal already rejected', type: 'warning');

            return;
        }

        if ($withdrawal->status === 'paid' || $withdrawal->payout_status === 'completed') {
            $this->dispatch('toast', message: 'Haiwezi kughairiwa — malipo yameshatumwa.', type: 'error');

            return;
        }

        $refunded = DB::transaction(function () use ($withdrawal): bool {
            $locked = WithdrawalRequest::query()->lockForUpdate()->find($withdrawal->id);

            if (! $locked || in_array($locked->status, ['rejected', 'refunded'], true)
                || $locked->status === 'paid' || $locked->payout_status === 'completed') {
                return false;
            }

            $user = $locked->user;

            if (! $user) {
                return false;
            }

            $refundAmount = (float) $locked->amount + (float) ($locked->charge_amount ?? 0);

            $alreadyRefunded = Transaction::query()
                ->where('user_id', $user->id)
                ->where('type', 'credit')
                ->where('reference', 'like', 'admin-reject-'.$locked->id.'-%')
                ->exists();

            if (! $alreadyRefunded) {
                $user->increment('wallet_balance', $refundAmount);

                Transaction::create([
                    'user_id' => $user->id,
                    'type' => 'credit',
                    'amount' => $refundAmount,
                    'description' => 'Refund: Ombi la kutoa pesa limeghairiwa (#'.$locked->id.')',
                    'balance_after' => $user->fresh()->wallet_balance,
                    'reference' => 'admin-reject-'.$locked->id.'-'.now()->timestamp,
                    'status' => 'completed',
                ]);
            }

            Transaction::query()
                ->where('user_id', $user->id)
                ->where(function ($q) use ($locked): void {
                    $q->where('reference', 'WD-'.$locked->id)
                        ->orWhere(function ($sub) use ($locked): void {
                            $sub->where('type', 'withdrawal')
                                ->where('status', 'processing')
                                ->where('amount', $locked->amount);
                        });
                })
                ->update(['status' => 'failed']);

            $locked->update([
                'status' => 'rejected',
                'payout_status' => 'failed',
                'processed_at' => now(),
            ]);

            return true;
        });

        if (! $refunded) {
            $this->dispatch('toast', message: 'Ombi hili limeshashughulikiwa.', type: 'warning');

            return;
        }

        $this->logAdminAction('cancel_withdrawal', $withdrawal, [
            'amount' => $withdrawal->amount,
        ]);

        $this->dispatch('toast', message: 'Withdrawal cancelled and refunded', type: 'success');
    }

    public function markWithdrawalPaid(int $withdrawalId): void
    {
        $withdrawal = WithdrawalRequest::findOrFail($withdrawalId);

        $withdrawal->update(['status' => 'paid']);

        $this->logAdminAction('mark_withdrawal_paid', $withdrawal, [
            'amount' => $withdrawal->amount,
        ]);

        $this->dispatch('toast', message: 'Withdrawal marked as paid', type: 'success');
    }

    public function exportTransactions()
    {
        $transactions = $this->getTransactionsQuery()->get();

        $this->logAdminAction('export_transactions', null, [
            'count' => $transactions->count(),
        ]);

        $filename = 'transactions_export_'.now()->format('Y-m-d_His').'.csv';

        return response()->streamDownload(function () use ($transactions) {
            $handle = fopen('php://output', 'w');

            // UTF-8 BOM so Excel displays non-ASCII characters properly
            fwrite($handle, "\xEF\xBB\xBF");

            fputcsv($handle, [
                'Ref ID',
                'Type',
                'Client / Employer',
                'Worker / Winga',
                'Job / Service Title',
                'Amount (TZS)',
                'Platform Fee (TZS)',
                'Worker Amount (TZS)',
                'Status',
                'Payment Method',
                'Date',
            ]);

            foreach ($transactions as $transaction) {
                $title = $transaction->job?->title ?? ($transaction->serviceRequest?->service?->title ?? 'N/A');
                fputcsv($handle, [
                    $transaction->payment_reference ?: ('PAY-'.$transaction->id),
                    $transaction->service_request_id ? 'Service' : 'Job',
                    $transaction->employer?->name ?? 'N/A',
                    $transaction->worker?->name ?? 'N/A',
                    $title,
                    $transaction->amount,
                    $transaction->platform_fee,
                    $transaction->worker_amount,
                    $transaction->status,
                    $transaction->payment_method ?? 'N/A',
                    $transaction->created_at?->format('Y-m-d H:i:s') ?? '',
                ]);
            }

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    /**
     * Sum subscription payments (amount_paid) for the current calendar month by plan slug.
     */
    public function subscriptionMonthlyTotalByPlan(string $planSlug): float
    {
        $ledgerTotal = SubscriptionPayment::tableReady()
            ? (float) SubscriptionPayment::query()
                ->where('plan_slug', $planSlug)
                ->where('paid_at', '>=', now()->startOfMonth())
                ->sum('amount')
            : 0.0;

        if ($ledgerTotal > 0) {
            return $ledgerTotal;
        }

        // Legacy rows that predate the payment ledger.
        return (float) Subscription::query()
            ->where(function ($q) use ($planSlug) {
                $q->whereHas('subscriptionPlan', fn ($q2) => $q2->where('slug', $planSlug))
                    ->orWhere('plan_slug', $planSlug);
            })
            ->whereYear('created_at', now()->year)
            ->whereMonth('created_at', now()->month)
            ->sum('amount_paid');
    }

    private function logAdminAction(string $action, $model, array $changes = []): void
    {
        \App\Models\AdminAuditLog::create([
            'admin_id' => auth()->id(),
            'action' => $action,
            'model_type' => $model ? get_class($model) : null,
            'model_id' => $model?->id,
            'old_values' => $changes['old'] ?? $changes['old_values'] ?? null,
            'new_values' => $changes['new'] ?? $changes['new_values'] ?? null,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }

    public function render()
    {
        return view('livewire.admin.malipo', [
            'transactions' => $this->transactions,
            'escrows' => $this->escrows,
            'withdrawals' => $this->withdrawals,
            'subscriptions' => $this->subscriptions,
            'stats' => [
                'totalRevenue' => $this->totalRevenue,
                'monthlyRevenue' => $this->monthlyRevenue,
                'todayRevenue' => $this->todayRevenue,
                'yesterdayRevenue' => $this->yesterdayRevenue,
                'currentEscrowBalance' => $this->currentEscrowBalance,
                'totalPaidToWorkers' => $this->totalPaidToWorkers,
                'totalRefunds' => $this->totalRefunds,
                'failedWithdrawalsCount' => $this->failedWithdrawalsCount,
                'failedWithdrawalsAmount' => $this->failedWithdrawalsAmount,
            ],
        ])
            ->layout('layouts.admin')
            ->title('Financial Control Center');
    }
}

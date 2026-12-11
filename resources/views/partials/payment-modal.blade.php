@php
    $showPaymentModal = !empty($paymentStatus)
        && $paymentStatus['has_setting']
        && $paymentStatus['is_active']
        && in_array($paymentStatus['state'], ['warning', 'due', 'overdue'], true);

    $paymentRestricted = $showPaymentModal && $paymentStatus['restricted'];
    $amount = number_format((float) ($paymentStatus['amount'] ?? 0), 2);
    $totalDebt = number_format((float) ($paymentStatus['total_debt'] ?? 0), 2);
    $dueDate = !empty($paymentStatus['due_date'])
        ? \Carbon\Carbon::parse($paymentStatus['due_date'])->format('d.m.Y')
        : '-';
@endphp

@if ($showPaymentModal)
    <div
        id="rs-payment"
        class="rs-pay"
        data-payment-root
        data-state="{{ $paymentStatus['state'] }}"
        data-restricted="{{ $paymentRestricted ? '1' : '0' }}"
        data-due-date="{{ $paymentStatus['due_date'] }}"
        data-check-url="{{ route('payment.status') }}"
        data-storage-key="rs-payment-warning-{{ $paymentStatus['due_date'] }}"
        data-today="{{ now(\App\Modules\Payment\Services\PaymentStatusService::TIMEZONE)->toDateString() }}"
        @unless ($paymentRestricted) hidden @endunless
    >
        <div class="rs-pay__backdrop" @unless ($paymentRestricted) data-payment-close @endunless></div>

        @if ($paymentRestricted)
            <div class="rs-pay__card rs-pay__card--blocked" role="dialog" aria-modal="true" aria-labelledby="rs-pay-title">
                <div class="rs-pay__art rs-pay__art--blocked">
                    <span class="material-symbols-outlined">payments</span>
                </div>

                <h2 id="rs-pay-title" class="rs-pay__title">Ödəniş tələb olunur</h2>
                <p class="rs-pay__desc">
                    Ödəniş müddətiniz başa çatıb. Xidmətlərdən istifadəyə davam etmək üçün
                    ödənişinizi həyata keçirin.
                </p>

                <dl class="rs-pay__facts">
                    <div class="rs-pay__fact">
                        <dt>Ödənilməli məbləğ</dt>
                        <dd>{{ $amount }} AZN</dd>
                    </div>
                    <div class="rs-pay__fact">
                        <dt>Ödəniş tarixi</dt>
                        <dd>{{ $dueDate }}</dd>
                    </div>
                    <div class="rs-pay__fact">
                        <dt>Gecikmə gün sayı</dt>
                        <dd data-payment-overdue>{{ (int) $paymentStatus['overdue_days'] }} gün</dd>
                    </div>
                    <div class="rs-pay__fact rs-pay__fact--strong">
                        <dt>Toplam borç tutarı</dt>
                        <dd data-payment-debt>{{ $totalDebt }} AZN</dd>
                    </div>
                </dl>

                <p class="rs-pay__contact">
                    Ödənişlə bağlı müraciət üçün bizimlə əlaqə saxlayın:
                    <a href="tel:{{ preg_replace('/\s+/', '', config('payments.contact_phone')) }}">{{ config('payments.contact_phone') }}</a>
                </p>

                <p class="rs-pay__feedback" data-payment-feedback hidden>
                    Ödəniş hələ təsdiqlənməyib. Ödəniş etdikdən sonra yenidən yoxlayın.
                </p>

                <button type="button" class="rs-pay__primary" data-payment-check>
                    <span class="material-symbols-outlined">refresh</span>
                    Ödəniş statusunu yoxla
                </button>

                <form method="POST" action="{{ route('logout') }}" class="rs-pay__logout">
                    @csrf
                    <button type="submit" class="rs-pay__ghost">Hesabdan çıxış</button>
                </form>
            </div>
        @else
            <div class="rs-pay__card rs-pay__card--warning" role="dialog" aria-modal="true" aria-labelledby="rs-pay-title">
                <button type="button" class="rs-pay__x" data-payment-close aria-label="Bağla">
                    <span class="material-symbols-outlined">close</span>
                </button>

                <div class="rs-pay__art rs-pay__art--warning">
                    <span class="material-symbols-outlined">schedule</span>
                </div>

                <h2 id="rs-pay-title" class="rs-pay__title">Ödəniş tarixi yaxınlaşır</h2>
                <p class="rs-pay__desc">
                    Növbəti ödəniş tarixinizə
                    <strong>{{ (int) $paymentStatus['days_left'] }} gün</strong> qalıb.
                    Xidmətlərdən fasiləsiz istifadə etmək üçün ödənişinizi vaxtında həyata keçirin.
                </p>

                <dl class="rs-pay__facts">
                    <div class="rs-pay__fact">
                        <dt>Ödəniş məbləği</dt>
                        <dd>{{ $amount }} AZN</dd>
                    </div>
                    <div class="rs-pay__fact">
                        <dt>Ödəniş tarixi</dt>
                        <dd>{{ $dueDate }}</dd>
                    </div>
                    <div class="rs-pay__fact">
                        <dt>Qalan gün sayı</dt>
                        <dd>{{ (int) $paymentStatus['days_left'] }} gün</dd>
                    </div>
                </dl>

                <button type="button" class="rs-pay__primary rs-pay__primary--warning" data-payment-close>
                    Bağla
                </button>
            </div>
        @endif
    </div>

    <script src="{{ asset('js/payment.js') }}?v={{ filemtime(public_path('js/payment.js')) }}" defer></script>
@endif

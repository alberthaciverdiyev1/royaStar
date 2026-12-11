<?php

namespace App\Modules\Payment\Console\Commands;

use App\Modules\Payment\Services\PaymentReminderService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class SendPaymentReminders extends Command
{
    protected $signature = 'payments:send-reminders
                            {--manual : Komandanı əl ilə işə salmaq üçün (eyni məntiq)}';

    protected $description = 'Ödəniş tarixi yaxınlaşan və gecikən istifadəçilərə avtomatik xatırlatma göndərir';

    public function handle(PaymentReminderService $reminders): int
    {
        try {
            $result = $reminders->sendDailyReminders();
        } catch (\Throwable $e) {
            // A reminder failure must never affect payment management or the site.
            Log::error('Payment reminders run failed: ' . $e->getMessage());

            $this->error('Xatırlatmalar göndərilərkən xəta baş verdi.');

            return self::FAILURE;
        }

        $this->info(sprintf(
            'Göndərildi: %d, keçildi: %d, uğursuz: %d, yenidən cəhd: %d',
            $result['sent'],
            $result['skipped'],
            $result['failed'],
            $result['retried'],
        ));

        return self::SUCCESS;
    }
}

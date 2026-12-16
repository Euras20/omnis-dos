<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Invoice;
use App\Models\Party;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Reminds credit customers about open invoices according to payment terms.
 * Sends near due date and after due date. Avoids daily spam via last_payment_reminder_at.
 */
final class CreditPaymentReminder implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public function handle(): void
    {
        $today = now()->toDateString();
        $cutoff = now()->subDays(3);

        $invoices = Invoice::query()
            ->whereNotNull('due_date')
            ->where('due_date', '<=', now()->addDays(7)->toDateString())
            ->where(function ($q) use ($cutoff) {
                $q->whereNull('last_payment_reminder_at')
                    ->orWhere('last_payment_reminder_at', '<=', $cutoff);
            })
            ->with('customer')
            ->get();

        foreach ($invoices as $invoice) {
            $open = DB::selectOne('SELECT invoice_open(?, ?) AS open', [$invoice->id, $today]);
            if ($open === null || (int) $open->open <= 0) {
                continue;
            }

            $email = $invoice->customer?->email;
            if ($email === null || $email === '') {
                continue;
            }

            $isOverdue = $invoice->due_date < now()->toDateString();
            $subject = $isOverdue
                ? 'Overdue payment reminder: Invoice '.$invoice->invoice_no
                : 'Payment reminder: Invoice '.$invoice->invoice_no.' due soon';

            DB::table('outbox')->insert([
                'id' => (string) Str::uuid(),
                'company_id' => $invoice->company_id,
                'aggregate_type' => 'invoice',
                'aggregate_id' => $invoice->id,
                'event_type' => 'email.send',
                'payload' => json_encode([
                    'companyId' => $invoice->company_id,
                    'to' => $email,
                    'subject' => $subject,
                    'body' => "Invoice {$invoice->invoice_no} has an open balance. Due date: {$invoice->due_date->format('Y-m-d')}.",
                    'entityType' => 'invoice',
                    'entityId' => $invoice->id,
                    'idempotencyKey' => 'pay-reminder-'.$invoice->id.'-'.now()->format('Y-m-d'),
                ], JSON_THROW_ON_ERROR),
                'status' => 'pending',
                'attempts' => 0,
                'available_at' => now(),
                'created_at' => now(),
            ]);

            $invoice->last_payment_reminder_at = now();
            $invoice->save();
        }

        Log::info('CreditPaymentReminder processed', ['count' => $invoices->count()]);
    }
}

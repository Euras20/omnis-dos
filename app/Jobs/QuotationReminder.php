<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Quotation;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Sends reminder emails for sent quotations that are still valid.
 * Cadence: every 3 days until valid_until or status changes.
 */
final class QuotationReminder implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public function handle(): void
    {
        $cutoff = now()->subDays(3);

        $quotations = Quotation::query()
            ->where('status', 'sent')
            ->where('valid_until', '>=', now()->toDateString())
            ->where(function ($q) use ($cutoff) {
                $q->whereNull('last_reminder_at')
                    ->orWhere('last_reminder_at', '<=', $cutoff);
            })
            ->with('customer')
            ->get();

        foreach ($quotations as $quotation) {
            $email = $quotation->customer?->email;
            if ($email === null || $email === '') {
                continue;
            }

            DB::table('outbox')->insert([
                'id' => (string) Str::uuid(),
                'company_id' => $quotation->company_id,
                'aggregate_type' => 'quotation',
                'aggregate_id' => $quotation->id,
                'event_type' => 'email.send',
                'payload' => json_encode([
                    'companyId' => $quotation->company_id,
                    'to' => $email,
                    'subject' => 'Reminder: Quotation '.$quotation->quotation_no.' is still valid',
                    'body' => "This is a reminder that quotation {$quotation->quotation_no} remains valid until {$quotation->valid_until->format('Y-m-d')}.",
                    'entityType' => 'quotation',
                    'entityId' => $quotation->id,
                    'idempotencyKey' => 'quot-reminder-'.$quotation->id.'-'.now()->format('Y-m-d'),
                ], JSON_THROW_ON_ERROR),
                'status' => 'pending',
                'attempts' => 0,
                'available_at' => now(),
                'created_at' => now(),
            ]);

            $quotation->last_reminder_at = now();
            $quotation->save();
        }

        Log::info('QuotationReminder processed', ['count' => $quotations->count()]);
    }
}

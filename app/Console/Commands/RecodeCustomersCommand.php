<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Party;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Recode existing customers from their name.
 * DOS Santos Limited → DSL. Collision → DSL-0001, DSL-0002.
 *
 * php artisan omnis:recode-customers
 * php artisan omnis:recode-customers --dry-run
 */
final class RecodeCustomersCommand extends Command
{
    protected $signature = 'omnis:recode-customers {--dry-run : Show changes without writing}';

    protected $description = 'Set existing customer codes from the company-name abbreviation';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        $customers = Party::query()->where('party_type', 'customer')->orderBy('name')->get();

        if ($customers->isEmpty()) {
            $this->info('No customers.');

            return self::SUCCESS;
        }

        $used = Party::query()->pluck('code')->map(fn ($c) => strtoupper((string) $c))->all();
        $used = array_fill_keys($used, true);
        $changed = 0;

        foreach ($customers as $customer) {
            $prefix = $this->abbreviate((string) $customer->name);
            $next = $this->allocate($prefix, $used, strtoupper((string) $customer->code));

            if ($next === strtoupper((string) $customer->code)) {
                $this->line("  keep  {$customer->code}  {$customer->name}");
                continue;
            }

            $this->line("  {$customer->code}  →  {$next}  {$customer->name}");
            $changed++;

            if (! $dry) {
                DB::table('party')->where('id', $customer->id)->update([
                    'code' => $next,
                    'updated_at' => now(),
                ]);
            }

            unset($used[strtoupper((string) $customer->code)]);
            $used[$next] = true;
        }

        $this->info($dry
            ? "Dry run. {$changed} customer(s) would change."
            : "Done. {$changed} customer(s) recoded.");

        return self::SUCCESS;
    }

    private function allocate(string $prefix, array $used, string $current): string
    {
        if (! isset($used[$prefix]) || $prefix === $current) {
            return $prefix;
        }

        $n = 1;
        while (isset($used[$prefix.'-'.sprintf('%04d', $n)])) {
            $n++;
        }

        return $prefix.'-'.sprintf('%04d', $n);
    }

    private function abbreviate(string $name): string
    {
        $ignore = ['limited', 'ltd', 'company', 'co', 'inc', 'incorporated', 'plc', 'llc', 'gmbh', 'the', 'and'];
        $words = preg_split('/\s+/', strtoupper(trim($name))) ?: [];
        $letters = '';
        foreach ($words as $word) {
            $clean = preg_replace('/[^A-Z]/', '', $word) ?? '';
            if ($clean === '' || in_array(strtolower($clean), $ignore, true)) {
                continue;
            }
            $letters .= $clean[0];
        }

        return substr($letters, 0, 6) ?: 'CUST';
    }
}

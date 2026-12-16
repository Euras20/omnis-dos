<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\AppUser;
use App\Modules\Identity\Actions\PasswordAuth;
use App\Shared\Company\CompanyContext;
use Illuminate\Console\Command;

/**
 * One-time (or re-runnable) command that emails every active user who has not
 * yet set a password. Used when switching from Cloudflare Access to password auth.
 *
 * php artisan omnis:send-set-password-links
 * php artisan omnis:send-set-password-links --dry-run
 */
final class SendSetPasswordLinksCommand extends Command
{
    protected $signature = 'omnis:send-set-password-links
                            {--dry-run : List users but do not send emails}';

    protected $description = 'Send set-password emails to existing users who have no password (Cloudflare → password migration)';

    public function handle(PasswordAuth $auth, CompanyContext $companyContext): int
    {
        $dry = (bool) $this->option('dry-run');

        $users = AppUser::query()
            ->where('is_active', true)
            ->whereNull('password')
            ->orderBy('email')
            ->get();

        if ($users->isEmpty()) {
            $this->info('No active users without a password. Nothing to do.');

            return self::SUCCESS;
        }

        $this->info(sprintf('Found %d active user(s) without a password.', $users->count()));

        foreach ($users as $user) {
            if ($dry) {
                $this->line("  [dry-run] would email {$user->email}");
                continue;
            }

            // CLI has no request middleware; set company so shared writers work.
            $companyContext->set((string) $user->company_id, (string) $user->id, 'cli-set-password');

            $auth->sendMigrationSetPasswordLink($user);
            $this->line("  sent to {$user->email}");
        }

        if ($dry) {
            $this->comment('Dry run complete. Re-run without --dry-run to send.');
        } else {
            $this->info('Done. Emails queued via outbox.');
        }

        return self::SUCCESS;
    }
}

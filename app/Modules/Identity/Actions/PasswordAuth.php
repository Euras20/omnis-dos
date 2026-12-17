<?php

declare(strict_types=1);

namespace App\Modules\Identity\Actions;

use App\Exceptions\BusinessRuleException;
use App\Exceptions\UnauthenticatedException;
use App\Models\AppUser;
use App\Models\AuthToken;
use App\Shared\Audit\AuditWriter;
use App\Shared\Company\CompanyContext;
use App\Shared\Outbox\OutboxWriter;
use App\Shared\Support\Uuid;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

final class PasswordAuth
{
    public function __construct(
        private readonly OutboxWriter $outboxWriter,
        private readonly AuditWriter $auditWriter,
        private readonly CompanyContext $companyContext,
    ) {
    }

    private function ensureCompany(AppUser $user): void
    {
        if (! $this->companyContext->isResolved()) {
            $this->companyContext->set((string) $user->company_id, (string) $user->id, 'auth');
        }
    }

    public function sendSetPasswordLink(AppUser $user): void
    {
        $this->sendLink($user, false);
    }

    public function sendMigrationSetPasswordLink(AppUser $user): void
    {
        $this->sendLink($user, true);
    }

    private function sendLink(AppUser $user, bool $migration): void
    {
        $this->ensureCompany($user);
        $token = Str::random(64);
        $this->storeToken($user, 'set_password', $token, now()->addHours(72));

        $link = rtrim(config('app.frontend_url', 'https://omnisdos.com'), '/').'/set-password?token='.$token;

        if ($migration) {
            $subject = 'Action required: set your password for Dos Santos Limited ERP';
            $body = "Hello,\n\n"
                ."We are switching Dos Santos Limited ERP from Cloudflare Access to email-and-password login.\n\n"
                ."Please set your password using the link below so you can continue to access the system:\n"
                ."{$link}\n\n"
                ."This link expires in 72 hours. After you set your password you will receive a verification code to confirm your email.\n\n"
                ."If you did not expect this message, contact your administrator.";
        } else {
            $subject = 'You have been added to Dos Santos Limited ERP';
            $body = "You have been added to Dos Santos Limited ERP.\n\n"
                ."Click the link below to set your password and get started:\n"
                ."{$link}\n\n"
                ."This link expires in 72 hours.";
        }

        $this->outboxWriter->record([
            'company_id' => $user->company_id,
            'aggregate_type' => 'user',
            'aggregate_id' => $user->id,
            'event_type' => 'email.send',
            'payload' => [
                'companyId' => $user->company_id,
                'to' => $user->email,
                'subject' => $subject,
                'body' => $body,
                'entityType' => 'user',
                'entityId' => $user->id,
                'idempotencyKey' => 'set-password-'.$user->id.'-'.now()->timestamp,
            ],
        ]);
    }

    /**
     * @return array{userId: string, email: string, otpRequired: bool}
     */
    public function setPassword(string $token, string $password): array
    {
        $authToken = $this->findValidToken($token, 'set_password');
        $user = $authToken->user;
        $this->ensureCompany($user);

        if (strlen($password) < 8) {
            throw new BusinessRuleException('Password must be at least 8 characters.');
        }

        DB::transaction(function () use ($user, $authToken, $password) {
            $user->password = Hash::make($password);
            $user->password_set_at = now();
            $user->save();

            $authToken->used_at = now();
            $authToken->save();

            $this->sendOtp($user);
        });

        return [
            'userId' => $user->id,
            'email' => $user->email,
            'otpRequired' => true,
        ];
    }

    public function sendOtp(AppUser $user): void
    {
        $this->ensureCompany($user);
        $otp = (string) random_int(100000, 999999);
        $token = Str::random(32);
        $this->storeToken($user, 'otp', $token, now()->addMinutes(15), $otp);

        $this->outboxWriter->record([
            'company_id' => $user->company_id,
            'aggregate_type' => 'user',
            'aggregate_id' => $user->id,
            'event_type' => 'email.send',
            'payload' => [
                'companyId' => $user->company_id,
                'to' => $user->email,
                'subject' => 'Your Dos Santos Limited ERP verification code',
                'body' => "Your verification code is: {$otp}\n\nIt expires in 15 minutes.",
                'entityType' => 'user',
                'entityId' => $user->id,
                'idempotencyKey' => 'otp-'.$user->id.'-'.now()->timestamp,
            ],
        ]);
    }

    public function verifyOtp(string $email, string $otp): array
    {
        $user = AppUser::query()->where('email', strtolower($email))->first();
        if ($user === null) {
            throw new UnauthenticatedException('Invalid code.');
        }
        $this->ensureCompany($user);

        $authToken = AuthToken::query()
            ->where('user_id', $user->id)
            ->where('type', 'otp')
            ->whereNull('used_at')
            ->where('expires_at', '>', now())
            ->orderByDesc('created_at')
            ->first();

        if ($authToken === null || $authToken->otp_code !== $otp) {
            if ($authToken) {
                $authToken->attempts++;
                $authToken->save();
                if ($authToken->attempts >= 5) {
                    $authToken->used_at = now();
                    $authToken->save();
                }
            }
            throw new UnauthenticatedException('Invalid or expired code.');
        }

        DB::transaction(function () use ($user, $authToken) {
            $authToken->used_at = now();
            $authToken->save();
            $user->email_verified_at = now();
            $user->save();
        });

        return $this->issueToken($user);
    }

    public function login(string $email, string $password): array
    {
        $key = 'login:'.strtolower($email).':'.request()->ip();
        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw new UnauthenticatedException('Too many attempts. Try again later.');
        }

        $user = AppUser::query()->where('email', strtolower($email))->first();
        if ($user === null || $user->password === null || ! Hash::check($password, $user->password)) {
            RateLimiter::hit($key, 900);
            throw new UnauthenticatedException('Invalid email or password.');
        }
        $this->ensureCompany($user);

        if (! $user->is_active) {
            throw new UnauthenticatedException('Account is deactivated.');
        }

        RateLimiter::clear($key);

        if ($user->email_verified_at === null) {
            $this->sendOtp($user);
            return [
                'userId' => $user->id,
                'email' => $user->email,
                'otpRequired' => true,
            ];
        }

        return $this->issueToken($user);
    }

    /**
     * Resend OTP. Same response whether or not the email exists (no user enumeration).
     *
     * @return array{sent: bool}
     */
    public function resendOtp(string $email): array
    {
        $key = 'otp-resend:'.strtolower($email).':'.request()->ip();
        if (RateLimiter::tooManyAttempts($key, 3)) {
            throw new UnauthenticatedException('Too many requests. Try again later.');
        }
        RateLimiter::hit($key, 900);

        $user = AppUser::query()->where('email', strtolower($email))->where('is_active', true)->first();
        if ($user !== null && $user->password !== null) {
            $this->sendOtp($user);
        }

        return ['sent' => true];
    }

    private function storeToken(AppUser $user, string $type, string $plain, $expires, ?string $otp = null): void
    {
        AuthToken::query()->where('user_id', $user->id)->where('type', $type)->whereNull('used_at')->update(['used_at' => now()]);

        $token = new AuthToken;
        $token->id = Uuid::v7();
        $token->company_id = $user->company_id;
        $token->user_id = $user->id;
        $token->type = $type;
        $token->token_hash = hash('sha256', $plain);
        $token->otp_code = $otp;
        $token->expires_at = $expires;
        $token->save();
    }

    private function findValidToken(string $plain, string $type): AuthToken
    {
        $hash = hash('sha256', $plain);
        $token = AuthToken::query()
            ->where('token_hash', $hash)
            ->where('type', $type)
            ->whereNull('used_at')
            ->where('expires_at', '>', now())
            ->first();

        if ($token === null) {
            throw new UnauthenticatedException('Invalid or expired token.');
        }

        return $token;
    }

    private function issueToken(AppUser $user): array
    {
        $header = $this->base64UrlEncode(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
        $payload = $this->base64UrlEncode(json_encode([
            'sub' => $user->id,
            'email' => $user->email,
            'company_id' => $user->company_id,
            'iat' => now()->timestamp,
            'exp' => now()->addHours(8)->timestamp,
        ]));
        $sig = $this->base64UrlEncode(hash_hmac('sha256', $header.'.'.$payload, config('app.key'), true));
        $jwt = $header.'.'.$payload.'.'.$sig;

        $this->auditWriter->write(
            action: 'auth.login',
            entityType: 'user',
            entityId: $user->id,
            detail: ['email' => $user->email],
            actorId: $user->id,
        );

        return [
            'token' => $jwt,
            'expiresIn' => 8 * 3600,
            'user' => [
                'id' => $user->id,
                'email' => $user->email,
                'displayName' => $user->display_name,
            ],
        ];
    }

    private function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}

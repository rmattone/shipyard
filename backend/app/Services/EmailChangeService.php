<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Changes the email of an account in two steps: the new address stays pending
 * until its owner opens the confirmation link, and the current address is told
 * about both the request and the result.
 */
class EmailChangeService
{
    public const EXPIRES_AFTER_MINUTES = 60;

    public const REQUESTS_PER_HOUR = 5;

    private const NOTHING_PENDING = [
        'pending_email' => null,
        'pending_email_token' => null,
        'pending_email_expires_at' => null,
    ];

    /**
     * @throws ValidationException
     */
    public function request(User $user, string $newEmail): void
    {
        // The log mailer delivers nothing and would write the token to the log
        if (config('mail.default') === 'log') {
            $this->fail('This installation cannot send email yet, so the address cannot be confirmed. Ask the administrator to configure the MAIL_* settings.');
        }

        if (! RateLimiter::attempt("email-change:{$user->id}", self::REQUESTS_PER_HOUR, fn () => true, 3600)) {
            $this->fail('Too many email changes. Try again later.');
        }

        $token = Str::random(64);
        $url = rtrim(config('app.url'), '/')."/app/email/confirm?token={$token}";

        try {
            // The current address first: no link goes out without this notice
            $this->send($user->email, 'Email change requested',
                "Someone asked to change the email of your ShipYard account to {$newEmail}.\n\n"
                .'Nothing changes until the new address is confirmed. If this was not you, change your password now: it cancels the request and signs out every other session.');

            $this->send($newEmail, 'Confirm your new email',
                "Open this link while signed in to ShipYard to use this address for your account:\n\n{$url}\n\n"
                .'The link works once and expires in '.self::EXPIRES_AFTER_MINUTES.' minutes. If you did not ask for this, ignore this message.');
        } catch (\Throwable $e) {
            report($e);
            $this->fail('The confirmation email could not be sent, so the address was not changed. Try again later.');
        }

        $user->forceFill([
            'pending_email' => $newEmail,
            'pending_email_token' => hash('sha256', $token),
            'pending_email_expires_at' => now()->addMinutes(self::EXPIRES_AFTER_MINUTES),
        ])->save();
    }

    /**
     * Apply the pending address of $user.
     *
     * @throws ValidationException
     */
    public function confirm(User $user, #[\SensitiveParameter] string $token): void
    {
        try {
            $oldEmail = DB::transaction(function () use ($user, $token) {
                // The lock makes the link work only once
                $locked = User::whereKey($user->id)->lockForUpdate()->firstOrFail();

                if ($locked->pending_email === null
                    || ! hash_equals($locked->pending_email_token, hash('sha256', $token))
                    || $locked->pending_email_expires_at->isPast()) {
                    $this->fail('This confirmation link is invalid or has expired.', 'token');
                }

                $oldEmail = $locked->email;
                $locked->forceFill([
                    'email' => $locked->pending_email,
                    'email_verified_at' => now(),
                    ...self::NOTHING_PENDING,
                ])->save();

                return $oldEmail;
            });
        } catch (UniqueConstraintViolationException) {
            $this->fail('Another account already uses this email.', 'token');
        }

        $user->refresh();

        try {
            $this->send($oldEmail, 'Email changed',
                "The email of your ShipYard account is now {$user->email}, and every other session was signed out.\n\n"
                .'If this was not you, contact the administrator of your ShipYard installation.');
        } catch (\Throwable $e) {
            // The change is done and this address was told about the request
            report($e);
        }
    }

    public function cancel(User $user): void
    {
        $user->forceFill(self::NOTHING_PENDING)->save();
    }

    private function send(string $to, string $subject, #[\SensitiveParameter] string $text): void
    {
        Mail::raw($text, fn ($message) => $message->to($to)->subject("ShipYard: {$subject}"));
    }

    private function fail(string $message, string $field = 'email'): never
    {
        throw ValidationException::withMessages([$field => [$message]]);
    }
}

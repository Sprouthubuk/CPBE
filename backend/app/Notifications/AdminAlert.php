<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification as Notifier;

/**
 * Something in the admin needs a person: a withdrawal to pay, ID to check, an order needing attention.
 * Sent to ADMIN_ALERT_EMAILS (comma separated), or the contact inbox when that isn't set.
 */
class AdminAlert extends Notification
{
    use Queueable;

    /** @param list<string> $lines */
    public function __construct(public string $subject, public array $lines, public string $path) {}

    public static function send(string $subject, array $lines, string $path): void
    {
        $to = array_values(array_filter(array_map('trim', explode(',', (string) (config('app.alert_emails') ?: config('app.contact_inbox'))))));
        if ($to === []) {
            return;
        }
        try {
            Notifier::route('mail', $to)->notify(new self($subject, $lines, $path));
        } catch (\Throwable $e) {
            Log::warning('Admin alert not sent', ['subject' => $subject]); // still on the dashboard
        }
    }

    /** Markdown's special characters escaped, so the line shows exactly as written. */
    public static function plain(string $line): string
    {
        return preg_replace('/([\\\\`*_{}\[\]()#+!|<>~])/', '\\\\$1', $line);
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $m = (new MailMessage)->subject('['.config('app.name').' Admin] '.$this->subject);
        // Lines can hold what a player typed (their name): plain text, never Markdown (no links or formatting from them).
        foreach ($this->lines as $line) {
            $m->line(self::plain($line));
        }

        return $m->action('Open The Admin', rtrim((string) config('app.url'), '/').$this->path)->salutation(config('app.name'));
    }
}

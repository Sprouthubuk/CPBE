<?php

namespace App\Notifications;

use App\Models\ContactMessage;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** SOW 2.21: the Client's response to a contact or complaint, written in the admin. */
class ContactReplied extends Notification
{
    public function __construct(public ContactMessage $message) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $m = $this->message;
        $mail = (new MailMessage)->subject('Our Reply To Your '.($m->kind === 'complaint' ? 'Complaint' : 'Message').' (Ref '.$m->reference.')')
            ->greeting(($name = $m->greetingName()) ? 'Hi '.$name.',' : 'Hello,');
        // Each line as written, on its own. The template escapes every line, so it shows as text, never as HTML.
        foreach (preg_split('/\R/', trim((string) $m->response)) as $line) {
            if (trim($line) !== '') {
                $mail->line(trim($line));
            }
        }

        return $mail->line('If you need anything else about this, get in touch quoting reference '.$m->reference.'.')
            ->action('Contact Us', rtrim((string) config('app.frontend_url'), '/').'/contact')
            ->salutation('The '.config('app.name').' team');
    }
}

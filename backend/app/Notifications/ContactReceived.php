<?php

namespace App\Notifications;

use App\Models\ContactMessage;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * SOW 2.21: the confirmation with the reference number. Their own message is never repeated back (the form can't be
 * used to send someone else an email with your words in it).
 */
class ContactReceived extends Notification
{
    public function __construct(public ContactMessage $message) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $m = $this->message;
        $complaint = $m->kind === 'complaint';

        return (new MailMessage)->subject(($complaint ? 'We’ve Received Your Complaint' : 'We’ve Received Your Message').' (Ref '.$m->reference.')')
            ->greeting('Hi '.$m->name.',')
            ->line($complaint
                ? 'Thank you for telling us. We take every complaint seriously and will look into it and reply by email.'
                : 'Thanks for getting in touch. We’ll reply by email as soon as we can.')
            ->markdown('notifications::email', ['blocks' => [['rows', array_values(array_filter([
                ['Reference', $m->reference],
                ['About', (string) $m->topic],
                $m->order_number ? ['Order', $m->order_number] : null,
                ['Received', $m->created_at?->timezone('Europe/London')->format('j M Y, H:i')],
            ]))]]])
            ->line('Please quote your reference if you contact us again about this.'
                .($complaint ? ' You can read how we handle complaints in our complaints policy.' : ''))
            ->action($complaint ? 'Our Complaints Policy' : 'Visit Our Help Pages', rtrim((string) config('app.frontend_url'), '/').($complaint ? '/legal/complaints' : '/faq'))
            ->salutation('The '.config('app.name').' team');
    }
}

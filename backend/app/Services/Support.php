<?php

namespace App\Services;

use App\Models\AdminAction;
use App\Models\ContactMessage;
use App\Models\User;
use App\Notifications\ContactReceived;
use App\Notifications\ContactReplied;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

/**
 * SOW 2.21: contacts and complaints. Every status change, note and response carries who and when; each is also in
 * the admin log. Emails go only to the address the message came from.
 */
class Support
{
    public function received(ContactMessage $m): void
    {
        try {
            Notification::route('mail', $m->email)->notify(new ContactReceived($m));
        } catch (\Throwable) {
            Log::warning('Contact confirmation not sent', ['reference' => $m->reference]); // it is in the admin
        }
    }

    public function setStatus(ContactMessage $m, string $status, User $admin): void
    {
        if (! isset(ContactMessage::STATUSES[$status])) {
            throw new \DomainException('Unknown status.');
        }
        if ($m->status === $status) {
            return;
        }
        $from = $m->status;
        $m->forceFill(['status' => $status])->save();
        AdminAction::record($admin, 'contact.status', $m->reference, null, ['from' => $from, 'to' => $status]);
    }

    public function addNote(ContactMessage $m, string $note, User $admin): void
    {
        $m->notes()->create(['admin_id' => $admin->id, 'note' => trim($note)]);
        AdminAction::record($admin, 'contact.note', $m->reference, null);
        if ($m->status === 'new') {
            $this->setStatus($m, 'in_progress', $admin);
        }
    }

    /**
     * Records the response and emails it. Resolved unless the admin keeps it open. False when the email couldn't be
     * sent (the response is still recorded, so it can be sent another way).
     */
    public function respond(ContactMessage $m, string $response, User $admin, bool $resolve = true): bool
    {
        DB::transaction(function () use ($m, $response, $admin, $resolve) {
            $m->forceFill(['response' => trim($response), 'responded_at' => now(), 'responded_by' => $admin->id])->save();
            AdminAction::record($admin, 'contact.responded', $m->reference, null);
            $this->setStatus($m, $resolve ? 'resolved' : 'in_progress', $admin);
        });
        try {
            Notification::route('mail', $m->email)->notify(new ContactReplied($m->refresh()));

            return true;
        } catch (\Throwable) {
            Log::warning('Contact response saved but not emailed', ['reference' => $m->reference]);

            return false;
        }
    }
}

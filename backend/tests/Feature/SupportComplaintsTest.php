<?php

namespace Tests\Feature;

use App\Filament\Resources\ContactMessages\Pages\ListContactMessages;
use App\Models\AdminAction;
use App\Models\ContactMessage;
use App\Models\ContactMessageNote;
use App\Notifications\ContactReceived;
use App\Notifications\ContactReplied;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

/** SOW 2.21 (9 Dec 2026): contacts and complaints with a reference, status, notes, response, dates and times. */
class SupportComplaintsTest extends TestCase
{
    private array $complaint = ['name' => 'Pat Jones', 'email' => 'pat@example.com', 'kind' => 'complaint', 'topic' => 'A win or prize',
        'orderNumber' => 'CP-1234', 'message' => 'My prize hasn’t arrived after three weeks.'];

    public function test_a_complaint_gets_a_reference_and_an_email_confirmation_without_their_words_in_it(): void
    {
        Notification::fake();
        $ref = $this->postJson('/api/contact', $this->complaint)->assertCreated()->json('reference');

        $this->assertMatchesRegularExpression('/^C[2-9A-HJKMNP-Z]{7}$/', $ref);
        $m = ContactMessage::query()->where('reference', $ref)->firstOrFail();
        $this->assertSame(['complaint', 'new', 'CP-1234'], [$m->kind, $m->status, $m->order_number]);
        Notification::assertSentTo(new AnonymousNotifiable, ContactReceived::class, function ($n, $channels, $notifiable) use ($ref) {
            $mail = $n->toMail($notifiable);
            $html = (string) $mail->render();

            return $notifiable->routes['mail'] === 'pat@example.com' && str_contains($mail->subject, $ref)
                && str_contains($html, $ref) && ! str_contains($html, 'three weeks');
        });
        $this->assertStringStartsWith('M', $this->postJson('/api/contact', ['kind' => 'contact'] + $this->complaint)->json('reference'));
    }

    public function test_staff_add_notes_change_status_and_reply_and_every_step_is_dated_and_logged(): void
    {
        Notification::fake();
        $ref = $this->postJson('/api/contact', $this->complaint)->json('reference');
        $m = ContactMessage::query()->where('reference', $ref)->firstOrFail();
        $this->actingAs($admin = $this->admin());

        Livewire::test(ListContactMessages::class)->callTableAction('note', $m, data: ['note' => 'Checked with the courier.']);
        $this->assertSame('in_progress', $m->refresh()->status, 'the first note picks it up');
        $this->assertSame('Checked with the courier.', $m->notes->first()->note);

        Livewire::test(ListContactMessages::class)->callTableAction('respond', $m, data: ['response' => "Sorry for the wait.\n\nIt was sent today & should arrive tomorrow.", 'resolve' => true]);
        $m->refresh();
        $this->assertSame(['resolved', $admin->id], [$m->status, $m->responded_by]);
        $this->assertNotNull($m->responded_at);
        $this->assertNotNull($m->handled_at, 'counts as handled on the dashboard');
        Notification::assertSentTo(new AnonymousNotifiable, ContactReplied::class, function ($n, $channels, $notifiable) use ($ref) {
            $html = (string) $n->toMail($notifiable)->render();

            return str_contains($html, 'It was sent today &amp; should arrive tomorrow.') && str_contains($html, $ref) && ! str_contains($html, '&amp;amp;');
        });

        Livewire::test(ListContactMessages::class)->removeTableFilter('status')->callTableAction('status', $m, data: ['status' => 'closed']);
        $this->assertNotNull($m->refresh()->closed_at);
        $this->assertSame(['contact.note', 'contact.status', 'contact.responded', 'contact.status', 'contact.status'],
            AdminAction::query()->where('subject', $ref)->orderBy('id')->pluck('action')->all());
    }

    public function test_notes_are_never_changed_or_deleted(): void
    {
        $m = ContactMessage::query()->create(['name' => 'A', 'email' => 'a@example.com', 'topic' => 'x', 'message' => 'Hello there, a question.']);
        $note = $m->notes()->create(['note' => 'First look.']);
        $this->expectException(\LogicException::class);
        ContactMessageNote::query()->findOrFail($note->id)->update(['note' => 'Changed']);
    }
}

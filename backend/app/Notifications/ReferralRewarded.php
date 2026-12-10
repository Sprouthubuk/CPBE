<?php

namespace App\Notifications;

use App\Models\Referral;
use App\Models\ReferralScheme;
use App\Models\Setting;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A referral qualified: the player's reward is waiting. A scheme referral (SOW 2.13) names this side's own reward
 * ($type, $amount); without one, the reward in Settings.
 */
class ReferralRewarded extends Notification
{
    use Queueable;

    public function __construct(public Referral $referral, public bool $toReferrer, public ?string $type = null, public ?int $amount = null) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $site = rtrim((string) config('app.frontend_url'), '/');
        if ($this->type !== null) {
            $kind = $this->type;
            $what = ReferralScheme::describe($this->type, (int) $this->amount);
        } else {
            $kind = Setting::get('referral_reward_type') === 'credit' ? 'credit' : 'tickets';
            $what = $kind === 'credit' ? '£'.number_format(((int) Setting::get('referral_reward_credit_pence')) / 100, 2).' bonus credit'
                : ((int) Setting::get('referral_reward_tickets')).' free tickets';
        }
        [$how, $button, $path] = match ($kind) {
            'credit' => ['It’s in your wallet as bonus credit: spend only, it can’t be withdrawn.', 'See Your Wallet', '/account/wallet'],
            'points' => ['They’re in your rewards balance, ready to spend on rewards.', 'See Your Rewards', '/account/loyalty'],
            default => ['Choose any live draw to use them on. They’re entered exactly like paid tickets.', 'Choose A Draw', '/account/refer'],
        };
        $why = $this->toReferrer ? 'Your friend joined with your link and made their first purchase.' : 'Thanks for joining with a friend’s link.';

        return (new MailMessage)->subject('You’ve Unlocked '.ucwords($what).'!')
            ->greeting('Hi '.$notifiable->first_name.',')
            ->line($why.' You’ve unlocked '.$what.'.')
            ->line($how)
            ->action($button, $site.$path)
            ->line('18+ UK only. Please play responsibly.')
            ->salutation('The '.config('app.name').' team');
    }
}

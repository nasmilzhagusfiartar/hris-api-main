<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

class AccountUnlockedNotification extends Notification
{
    use Queueable;

    public function __construct(
        private bool $requirePasswordChange = true
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'account_unlocked',
            'title' => $this->requirePasswordChange
                ? 'Account Unlocked — Password Change Required'
                : 'Account Unlocked',
            'message' => $this->requirePasswordChange
                ? 'Your account has been unlocked by Admin. For your security, please set a new password.'
                : 'Your account has been unlocked by Admin.',
            'link' => '/settings?tab=security',
            'require_password_change' => $this->requirePasswordChange,
        ];
    }
}

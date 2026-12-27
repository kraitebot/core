<?php

declare(strict_types=1);

namespace Kraite\Core\Observers;

use Kraite\Core\Enums\NotificationLogStatus;
use Kraite\Core\Models\NotificationLog;
use Kraite\Core\Models\User;

final class NotificationLogObserver
{
    /**
     * Handle the NotificationLog "updated" event.
     * Manages the user behaviour flag that announces a bounced email.
     */
    public function updated(NotificationLog $notificationLog): void
    {
        // Only process mail channel bounces
        if ($notificationLog->channel !== 'mail') {
            return;
        }

        // Check if status changed to soft or hard bounce
        if ($notificationLog->wasChanged('status')) {
            $newStatus = $notificationLog->status;
            $originalStatus = $notificationLog->getOriginal('status');

            $bounceValues = [
                NotificationLogStatus::SoftBounced->value,
                NotificationLogStatus::HardBounced->value,
            ];
            $recoveryValues = [
                NotificationLogStatus::Delivered->value,
                NotificationLogStatus::Opened->value,
            ];

            // Handle bounce detection (status changed TO bounce)
            if (in_array($newStatus, $bounceValues, true)) {
                $this->handleBounceDetection($notificationLog);
            }

            // Handle bounce recovery (status changed FROM bounce TO delivered/opened)
            if (in_array($originalStatus, $bounceValues, true)
                && in_array($newStatus, $recoveryValues, true)) {
                $this->handleBounceRecovery($notificationLog);
            }
        }
    }

    /**
     * Handle bounce detection - set the behaviour flag.
     */
    private function handleBounceDetection(NotificationLog $notificationLog): void
    {
        // Find user by recipient email
        $user = User::where('email', $notificationLog->recipient)->first();

        // Skip if user not found or is virtual admin
        if (! $user || $user->is_virtual) {
            return;
        }

        $behaviours = $user->behaviours ?? [];
        $behaviours['should_announce_bounced_email'] = true;
        $user->behaviours = $behaviours;
        $user->save();
    }

    /**
     * Handle bounce recovery - clear behaviour flag.
     */
    private function handleBounceRecovery(NotificationLog $notificationLog): void
    {
        // Find user by recipient email
        $user = User::where('email', $notificationLog->recipient)->first();

        if (! $user) {
            return;
        }

        // Clear the behaviour flag
        $behaviours = $user->behaviours ?? [];
        unset($behaviours['should_announce_bounced_email']);
        $user->behaviours = $behaviours;
        $user->save();
    }
}

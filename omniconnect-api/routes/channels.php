<?php

use Illuminate\Support\Facades\Broadcast;

// Private tenant channel: every inbox/notification/calling event for one business.
Broadcast::channel('business.{businessId}', function ($user, string $businessId) {
    $membership = $user->membership($businessId);

    return $membership && $membership->is_active;
});

Broadcast::channel('user.{userId}', fn ($user, string $userId) => $user->id === $userId);

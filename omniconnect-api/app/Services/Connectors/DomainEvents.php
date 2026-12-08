<?php

namespace App\Services\Connectors;

use App\Models\Contact;
use App\Models\Conversation;

/** Fires the messaging-core domain events (owned by the core half) from connector code paths. */
final class DomainEvents
{
    public static function contactCreated(Contact $contact): void
    {
        $class = 'App\Events\Domain\ContactCreated';
        if (class_exists($class)) {
            event(new $class($contact));
        }
    }

    public static function conversationAssigned(Conversation $conversation): void
    {
        $class = 'App\Events\Domain\ConversationAssigned';
        if (class_exists($class)) {
            event(new $class($conversation));
        }
    }
}

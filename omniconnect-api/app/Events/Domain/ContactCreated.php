<?php

namespace App\Events\Domain;

use App\Models\Contact;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A contact was created (UI, import or first inbound message).
 * Plain (non-broadcast) domain event; listeners run synchronously with the tenant already set.
 */
class ContactCreated
{
    use Dispatchable, SerializesModels;

    public function __construct(public Contact $contact) {}
}

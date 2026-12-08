<?php

namespace App\Services\Payments;

/** Raised by createForConversation() when a payment request cannot be created or sent. */
class PaymentRequestException extends \RuntimeException {}

<?php

namespace App\Services\Connectors;

/** Event types an outgoing connector webhook can subscribe to (reference names + OmniConnect additions). */
final class ConnectorWebhookEvents
{
    public const MESSAGE_RECEIVED = 'message_received';
    public const NEW_CONTACT_MESSAGE = 'new_contact_message';
    public const SESSION_MESSAGE_SENT = 'session_message_sent';
    public const TEMPLATE_MESSAGE_SENT = 'template_message_sent';
    public const MESSAGE_DELIVERED = 'message_delivered';
    public const MESSAGE_READ = 'message_read';
    public const MESSAGE_REPLIED = 'message_replied';
    public const CALL_STATUS = 'call_status';
    public const PAYMENT_CAPTURED = 'payment_captured';
    public const TEMPLATE_MESSAGE_FAILED = 'template_message_failed';
    public const SESSION_MESSAGE_FAILED = 'session_message_failed';
    public const CTA_BUTTON_CLICKED = 'cta_button_clicked';
    // OmniConnect additions
    public const CONVERSATION_ASSIGNED = 'conversation_assigned';
    public const CONTACT_CREATED = 'contact_created';

    public static function options(): array
    {
        return [
            ['value' => self::MESSAGE_RECEIVED, 'label' => 'Message Received'],
            ['value' => self::CALL_STATUS, 'label' => 'Call Status'],
            ['value' => self::NEW_CONTACT_MESSAGE, 'label' => 'New Contact Message'],
            ['value' => self::SESSION_MESSAGE_SENT, 'label' => 'Session Message Sent'],
            ['value' => self::TEMPLATE_MESSAGE_SENT, 'label' => 'Template Message Sent'],
            ['value' => self::MESSAGE_DELIVERED, 'label' => 'Sent Message is DELIVERED'],
            ['value' => self::MESSAGE_READ, 'label' => 'Sent Message is READ'],
            ['value' => self::MESSAGE_REPLIED, 'label' => 'Sent Message is REPLIED'],
            ['value' => self::PAYMENT_CAPTURED, 'label' => 'Payment Captured'],
            ['value' => self::TEMPLATE_MESSAGE_FAILED, 'label' => 'Template message FAILED'],
            ['value' => self::SESSION_MESSAGE_FAILED, 'label' => 'Session message FAILED'],
            ['value' => self::CTA_BUTTON_CLICKED, 'label' => 'CTA Button Clicked'],
            ['value' => self::CONVERSATION_ASSIGNED, 'label' => 'Conversation Assigned'],
            ['value' => self::CONTACT_CREATED, 'label' => 'Contact Created'],
        ];
    }

    /** @return string[] */
    public static function all(): array
    {
        return array_column(self::options(), 'value');
    }
}

<?php

namespace App\Services\Connectors;

/**
 * Connector API scopes — capability flags granted to a connector API token.
 * Single source of truth: the public endpoints enforce these, the dashboard renders GROUPS.
 */
final class ConnectorScopes
{
    public const CONTACTS_READ = 'contacts:read';
    public const CONTACTS_WRITE = 'contacts:write';
    public const MESSAGES_READ = 'messages:read';
    public const MESSAGES_SEND = 'messages:send';
    public const CONVERSATIONS_READ = 'conversations:read';
    public const CONVERSATIONS_WRITE = 'conversations:write';
    public const CONVERSATIONS_ASSIGN = 'conversations:assign';
    public const TEMPLATES_READ = 'templates:read';
    public const TEMPLATES_WRITE = 'templates:write';
    public const TEMPLATES_SYNC = 'templates:sync';
    public const CAMPAIGNS_READ = 'campaigns:read';
    public const CAMPAIGNS_WRITE = 'campaigns:write';
    public const CAMPAIGNS_SEND = 'campaigns:send';
    public const SEGMENTS_READ = 'segments:read';
    public const SEGMENTS_WRITE = 'segments:write';
    public const ANALYTICS_READ = 'analytics:read';
    public const MEDIA_READ = 'media:read';
    public const MEDIA_WRITE = 'media:write';
    public const OPERATORS_READ = 'operators:read';
    public const OPERATORS_ASSIGN = 'operators:assign';

    /** Grouped scope options returned by GET /connectors/api/scopes (for the UI). */
    public static function groups(): array
    {
        return [
            ['group' => 'Contacts', 'scopes' => [
                ['scope' => self::CONTACTS_READ, 'description' => 'Read contacts and their attributes.'],
                ['scope' => self::CONTACTS_WRITE, 'description' => 'Create, update and delete contacts. Deleting a contact also removes its conversations and call history.'],
            ]],
            ['group' => 'Messages', 'scopes' => [
                ['scope' => self::MESSAGES_READ, 'description' => 'Read messages.'],
                ['scope' => self::MESSAGES_SEND, 'description' => 'Send messages.'],
            ]],
            ['group' => 'Conversations', 'scopes' => [
                ['scope' => self::CONVERSATIONS_READ, 'description' => 'Read conversations.'],
                ['scope' => self::CONVERSATIONS_WRITE, 'description' => 'Update conversations (status, notes, tags).'],
                ['scope' => self::CONVERSATIONS_ASSIGN, 'description' => 'Assign conversations to operators or teams.'],
            ]],
            ['group' => 'Templates', 'scopes' => [
                ['scope' => self::TEMPLATES_READ, 'description' => 'Read message templates.'],
                ['scope' => self::TEMPLATES_WRITE, 'description' => 'Create and update message templates.'],
                ['scope' => self::TEMPLATES_SYNC, 'description' => 'Sync message templates with the provider.'],
            ]],
            ['group' => 'Campaigns', 'scopes' => [
                ['scope' => self::CAMPAIGNS_READ, 'description' => 'Read campaigns and their status.'],
                ['scope' => self::CAMPAIGNS_WRITE, 'description' => 'Create and manage campaigns.'],
                ['scope' => self::CAMPAIGNS_SEND, 'description' => 'Send / launch campaigns.'],
            ]],
            ['group' => 'Segments', 'scopes' => [
                ['scope' => self::SEGMENTS_READ, 'description' => 'Read segments.'],
                ['scope' => self::SEGMENTS_WRITE, 'description' => 'Create and update segments.'],
            ]],
            ['group' => 'Analytics', 'scopes' => [
                ['scope' => self::ANALYTICS_READ, 'description' => 'Read analytics and reports.'],
            ]],
            ['group' => 'Media', 'scopes' => [
                ['scope' => self::MEDIA_READ, 'description' => 'Read media assets.'],
                ['scope' => self::MEDIA_WRITE, 'description' => 'Upload and manage media assets.'],
            ]],
            ['group' => 'Operators', 'scopes' => [
                ['scope' => self::OPERATORS_READ, 'description' => 'Read operators / agents.'],
                ['scope' => self::OPERATORS_ASSIGN, 'description' => 'Assign work to operators / agents.'],
            ]],
        ];
    }

    /** @return string[] every valid scope string */
    public static function all(): array
    {
        return array_values((new \ReflectionClass(self::class))->getConstants());
    }

    public static function isValid(string $scope): bool
    {
        return in_array($scope, self::all(), true);
    }
}

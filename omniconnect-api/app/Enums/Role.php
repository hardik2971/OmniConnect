<?php

namespace App\Enums;

enum Role: string
{
    case Owner = 'owner';
    case Administrator = 'administrator';
    case BroadcastManager = 'broadcast_manager';
    case TemplateManager = 'template_manager';
    case ContactManager = 'contact_manager';
    case Operator = 'operator';
    case Developer = 'developer';
    case DashboardViewer = 'dashboard_viewer';
    case BillingManager = 'billing_manager';
    case AutomationManager = 'automation_manager';

    /** @return string[] */
    public static function values(): array
    {
        return array_map(fn (self $r) => $r->value, self::cases());
    }

    /** Roles that pass every gate. */
    public static function superRoles(): array
    {
        return [self::Owner->value, self::Administrator->value];
    }
}

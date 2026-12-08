<?php

namespace App\Services\Sequences;

use App\Support\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Read-only access to the core half's material tables (text_materials / media_materials),
 * tenant-scoped by business_id. Returns null when the table or row doesn't exist.
 */
final class MaterialLookup
{
    public static function text(string $id): ?array
    {
        return self::row('text_materials', $id);
    }

    public static function media(string $id): ?array
    {
        return self::row('media_materials', $id);
    }

    private static function row(string $table, string $id): ?array
    {
        if (! Schema::hasTable($table)) {
            return null;
        }
        $row = DB::table($table)->where('id', $id)->where('business_id', Tenant::id())->first();
        if (! $row) {
            return null;
        }
        $row = (array) $row;
        if (Schema::hasColumn($table, 'deleted_at') && ! empty($row['deleted_at'])) {
            return null;
        }

        return $row;
    }
}

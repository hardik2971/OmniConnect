<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * A key left empty in .env.example arrives as '' (not null), so env('KEY', $default) returns '' and the default is
 * lost for anyone who copies the example file. Config must read such keys as (env('KEY') ?: $default).
 */
class EnvExampleDefaultsTest extends TestCase
{
    public function test_keys_left_empty_in_env_example_keep_their_config_defaults(): void
    {
        $root = dirname(__DIR__, 2);
        preg_match_all('/^([A-Z0-9_]+)=\s*$/m', (string) file_get_contents($root.'/.env.example'), $m);
        $empty = array_flip($m[1]);

        $lost = [];
        foreach (glob($root.'/config/*.php') as $file) {
            preg_match_all("/env\\(\\s*'([A-Z0-9_]+)'\\s*,\\s*([^)]+?)\\)/", (string) file_get_contents($file), $calls, PREG_SET_ORDER);
            foreach ($calls as [$call, $key, $default]) {
                $default = trim($default);
                $guarded = str_contains((string) file_get_contents($file), "env('{$key}') === ''");
                if (isset($empty[$key]) && ! in_array(strtolower($default), ['null', "''", 'false'], true) && ! $guarded) {
                    $lost[] = basename($file).": {$call}";
                }
            }
        }

        $this->assertSame([], $lost, 'Empty .env.example values would override these defaults; use (env(KEY) ?: default).');
    }
}

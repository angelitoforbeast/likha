<?php

namespace Tests\Feature\Company;

use App\Services\ChatbotFields;
use App\Support\PageType;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Amendment 424-1 (5): the guard of the three spec 424 entries of scan-allow.php. The scan flags them because they name
 * "appointments" (the page type word, also a company table). This keeps them honest: each method reads only the tables
 * named here, so a later edit that reads another company table fails this test instead of hiding behind the allow entry.
 */
class ScanAllow424Test extends TestCase
{
    /** method => the tables it may read (DB::table names and models) */
    private const ALLOWED = [
        [ChatbotFields::class, 'usedFor', []],
        [ChatbotFields::class, 'usedForMap', ['app_settings']],
        [PageType::class, 'anyAppointmentsPage', ['page_settings', 'Appointment']],
    ];

    private function body(string $class, string $method): string
    {
        $m = new ReflectionMethod($class, $method);
        $lines = file($m->getFileName());

        return implode('', array_slice($lines, $m->getStartLine() - 1, $m->getEndLine() - $m->getStartLine() + 1));
    }

    public function test_424_1_the_allowed_methods_read_only_their_own_tables(): void
    {
        $allow = require __DIR__ . '/scan-allow.php';
        foreach (self::ALLOWED as [$class, $method, $tables]) {
            $file = str_replace(['App\\', '\\'], ['app/', '/'], $class) . '.php';
            $this->assertArrayHasKey($file . '::' . $method, $allow, $method . ' is still an allow entry');
            $body = $this->body($class, $method);
            preg_match_all("/DB::table\\('([a-z_]+)'\\)/", $body, $t);
            preg_match_all('/\\\\?([A-Z][A-Za-z]+)::(?:query|where|whereKey|exists)\\(/', $body, $models);
            $read = array_values(array_unique([...$t[1], ...array_diff($models[1], ['DB', 'Schema', 'Company', 'BusinessType', 'PageSettings', 'Cache', 'self', 'static'])]));
            $this->assertSame([], array_values(array_diff($read, $tables)), $method . ' reads only ' . implode(', ', $tables ?: ['nothing']));
            $this->assertStringNotContainsString('DB::select', $body, $method);
            $this->assertStringNotContainsString('DB::statement', $body, $method);
        }
    }
}

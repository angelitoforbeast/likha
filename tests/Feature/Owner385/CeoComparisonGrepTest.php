<?php

namespace Tests\Feature\Owner385;

use PHPUnit\Framework\TestCase;

/**
 * Spec 385 A.2: no place in the app compares a role to CEO for access except through the one helper
 * (App\Support\AccountRoles::isCeoOrOwner and its kin), which lets an Owner through wherever a CEO goes.
 *
 * Every line of app/, routes/ and resources/views/ (PHP and Blade, comment lines left out) that names the CEO role is
 * flagged: a 'CEO' or "CEO" string, a regex or SQL text that matches "ceo" as a whole role, a comparison with 'ceo', or
 * AccountRoles::CEO. A flagged line passes only when ceo-allow-385.php lists it (file and a piece of the line) with a
 * reviewed reason: it only displays the role name, it is a role list the Owner is part of through another way, or it is a
 * rule about the CEO role itself (who may give it). AccountRoles.php, the helper, is not scanned. An allow entry that no
 * longer matches any line fails too, so the list never goes stale.
 */
class CeoComparisonGrepTest extends TestCase
{
    private const DIRS = ['app', 'routes', 'resources/views'];

    private const HELPER = 'app/Support/AccountRoles.php';

    /** What names the CEO role on a line. */
    private const PATTERNS = [
        'a CEO string' => '/[\'"]CEO[\'"]/',
        // Lower case: the regexes and SQL of role checks write "ceo"; a label such as "Item Val. (CEO)" is display.
        'a regex or SQL that matches ceo as a role' => '/(\^|\(|\|)\s*ceo\s*(\$|\)|\|)|LIKE\s+\'ceo|=\s*\'ceo\'|IN\s*\([^)]*\'ceo\'/',
        'a comparison with ceo' => '/(===|!==|==|!=)\s*[\'"]ceo[\'"]|[\'"]ceo[\'"]\s*(===|!==|==|!=)|strcasecmp\([^;]*[\'"]ceo[\'"]/i',
        'AccountRoles::CEO' => '/AccountRoles::CEO\b/',
    ];

    public function test_S_385_A_2_no_direct_access_comparison_to_ceo_remains_outside_the_helper(): void
    {
        $root = dirname(__DIR__, 3);
        $allow = require __DIR__ . '/ceo-allow-385.php';
        $flagged = [];
        $used = [];
        foreach (self::DIRS as $dir) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $file) {
                if (!str_ends_with($file->getFilename(), '.php')) continue;
                $rel = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
                if ($rel === self::HELPER) continue;
                foreach (file($file->getPathname()) as $n => $line) {
                    if ($this->isComment($line)) continue;
                    $why = $this->names($line);
                    if ($why === null) continue;
                    $key = $this->allowed($allow[$rel] ?? [], $line);
                    if ($key !== null) {
                        $used[$rel][$key] = true;
                        continue;
                    }
                    $flagged[] = $rel . ':' . ($n + 1) . ' (' . $why . '): ' . trim($line);
                }
            }
        }
        $this->assertSame([], $flagged, "Compare roles through AccountRoles::isCeoOrOwner (or list the line, with its reason, in ceo-allow-385.php):\n" . implode("\n", $flagged));

        $stale = [];
        foreach ($allow as $rel => $entries) {
            foreach (array_keys($entries) as $piece) {
                if (!isset($used[$rel][$piece])) $stale[] = $rel . ': ' . $piece;
            }
        }
        $this->assertSame([], $stale, "Allow entries that match no line any more (remove them):\n" . implode("\n", $stale));
    }

    public function test_S_385_A_2_the_scan_finds_each_kind_of_comparison(): void
    {
        foreach ([
            "if (\$role === 'CEO') return true;",
            "if (preg_match('/^ceo\$/iu', \$norm)) abort(404);",
            "return preg_match('/^(ceo|marketing)\$/iu', \$r) === 1;",
            "->whereRaw(\"LOWER(TRIM(ep.role)) = 'ceo'\")",
            "return strcasecmp(trim(\$role), 'CEO') === 0;",
            "if (\$r === 'ceo') {",
            "return \$actor === AccountRoles::CEO;",
            "@if(in_array(\$role, ['CEO', 'Marketing']))",
        ] as $line) {
            $this->assertNotNull($this->names($line), $line);
        }
        foreach ([
            "if (AccountRoles::isCeoOrOwner(\$role)) return true;",
            "// the CEO sees everything",
            "\$isCeo = \$this->isCeo();",
            "'ceoAction' => \$x,",
        ] as $line) {
            $this->assertNull($this->names($line), $line);
        }
    }

    private function names(string $line): ?string
    {
        foreach (self::PATTERNS as $why => $re) {
            if (preg_match($re, $line)) return $why;
        }

        return null;
    }

    private function isComment(string $line): bool
    {
        $t = ltrim($line);

        return $t === '' || str_starts_with($t, '*') || str_starts_with($t, '//') || str_starts_with($t, '/*')
            || str_starts_with($t, '#') || str_starts_with($t, '{{--');
    }

    /** The allow entry (a piece of the line) that covers $line, or null. */
    private function allowed(array $entries, string $line): ?string
    {
        foreach (array_keys($entries) as $piece) {
            if (str_contains($line, $piece)) return $piece;
        }

        return null;
    }
}

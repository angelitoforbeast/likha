<?php

namespace Tests\Feature\Company\S381;

use Tests\TestCase;

/**
 * Spec 381 D1: the stale copy app/Http/Controllers/MacroImportController.php (it declared a second MacroGsheetController
 * with unscoped import runs; loading it first replaced the live class) and the unused SenderMappingService are gone.
 */
class D1StaleFilesGoneTest extends TestCase
{
    public function test_S_381_1_D1_the_stale_files_are_gone_and_the_live_controller_is_scoped(): void
    {
        $this->assertFileDoesNotExist(base_path('app/Http/Controllers/MacroImportController.php'));
        $this->assertFileDoesNotExist(base_path('app/Services/SenderMappingService.php'));
        $this->assertFalse(class_exists(\App\Http\Controllers\MacroImportController::class));
        $this->assertSame(realpath(base_path('app/Http/Controllers/MacroGsheetController.php')),
            realpath((new \ReflectionClass(\App\Http\Controllers\MacroGsheetController::class))->getFileName()));
    }
}

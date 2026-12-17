<?php

namespace Tests\Feature\Roles4195;

use App\Http\Controllers\BarcodeGeneratorController;
use App\Http\Controllers\CampaignAssignmentController;
use App\Http\Controllers\ChatbotOwnersController;
use App\Http\Controllers\CPPController;
use App\Http\Controllers\ItemController;
use App\Http\Controllers\JntTrackSyncController;
use App\Http\Controllers\JntUploadController;
use App\Http\Controllers\JntUploadV2Controller;
use App\Http\Controllers\MetaAdsController;
use App\Http\Controllers\OrderEncodeController;
use App\Http\Controllers\OrderEncodeFinalController;
use App\Http\Controllers\OwnerPrivateController;
use App\Http\Controllers\PhoneWhitelistController;
use App\Http\Controllers\PlaybookController;
use App\Http\Controllers\PromptGeneratorController;
use App\Http\Controllers\QueueManagerController;
use App\Http\Controllers\ValidationListController;
use App\Models\User;
use App\Services\OwnerPrivate\OwnerPrivateRead;
use App\Services\SiteReads\Pages\Checker1\Checker1Access;
use App\Support\AiCheckerAccess;
use App\Support\Roles;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Feature\Auth\AuthTestCase;

require_once __DIR__ . '/../Auth/AuthTestCase.php';

/**
 * Spec 419-5 item 2: the screens opened to a fixed list of roles give every new role of the 419 list the answer of the
 * role of before 419 it stands for (App\Support\Roles): the marketing ladder Marketing Staff 1's, the Marketing Manager
 * Marketing - OIC's, the marketing assistants and data encoders Data Encoder's (their OIC: Data Encoder - OIC's). QA,
 * which is in neither department, gets in nowhere.
 */
class FixedListScreensTest extends AuthTestCase
{
    /** The checks open to the marketing roles (Marketing - OIC and Marketing Staff 1 both pass). */
    private const MARKETING = [
        'Item page' => [ItemController::class, 'checkAccess'],
        'Order encode' => [OrderEncodeController::class, 'checkAccess'],
        'Order encode final' => [OrderEncodeFinalController::class, 'checkAccess'],
        'Playbook' => [PlaybookController::class, 'checkAccess'],
        'Phone whitelist' => [PhoneWhitelistController::class, 'canAccess'],
        'Validation lists' => [ValidationListController::class, 'canAccess'],
        'Barcode generator' => [BarcodeGeneratorController::class, 'checkAccess'],
        'Prompt generator' => [PromptGeneratorController::class, 'checkAccess'],
        'J&T track sync' => [JntTrackSyncController::class, 'checkAccess', 'gate'],
        'Waybill upload' => [JntUploadController::class, 'canUpload'],
        'Marketing Summary' => [OwnerPrivateRead::class, 'checkAccess'],
        'Marketing Summary action note' => [OwnerPrivateController::class, 'checkActionWriteAccess'],
        'Campaign assignments read' => [CampaignAssignmentController::class, 'checkReadAccess'],
        'CPP timeline' => [CPPController::class, 'timelineRole', 'static'],
        'AI Checker' => [AiCheckerAccess::class, 'roleAllowed', 'static'],
        'Owners' => [ChatbotOwnersController::class, 'opens', 'static'],
        'Ad accounts' => [MetaAdsController::class, 'mayChooseAccounts', 'static'],
    ];

    /** The checks open to Marketing - OIC only (not to Marketing Staff 1). */
    private const MARKETING_OIC = [
        'Playbook delete' => [PlaybookController::class, 'checkDeleteAccess'],
        'Phone whitelist delete' => [PhoneWhitelistController::class, 'canDelete'],
        'Validation lists delete' => [ValidationListController::class, 'canDelete'],
        'Marketing Summary logs' => [OwnerPrivateRead::class, 'checkLogsAccess'],
        'Marketing Summary write' => [OwnerPrivateController::class, 'checkWriteAccess'],
        'Item supplier work' => [ItemController::class, 'canSupplierWork'],
        'Campaign assignments write' => [CampaignAssignmentController::class, 'checkWriteAccess'],
        'Queue manager' => [QueueManagerController::class, 'checkAccess'],
        'Waybill V2' => [JntUploadV2Controller::class, 'checkAccess'],
    ];

    /** role => the role of before 419 it must answer as */
    public static function roles(): array
    {
        return [
            'Marketing Staff 2' => ['Marketing Staff 2', 'Marketing Staff 1'],
            'Marketing Staff 3' => ['Marketing Staff 3', 'Marketing Staff 1'],
            'Senior Marketing' => ['Senior Marketing', 'Marketing Staff 1'],
            'Marketing Manager' => ['Marketing Manager', 'Marketing - OIC'],
            'Marketing Assistant 1' => ['Marketing Assistant 1', 'Data Encoder'],
            'Marketing Assistant 3' => ['Marketing Assistant 3', 'Data Encoder'],
            'Data Encoder 2' => ['Data Encoder 2', 'Data Encoder'],
            'Senior Data Encoder' => ['Senior Data Encoder', 'Data Encoder'],
            'Marketing Assistant - OIC' => ['Marketing Assistant - OIC', 'Data Encoder - OIC'],
        ];
    }

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Roles::forget();
    }

    private function as(string $role): User
    {
        $user = $this->user($role, 'u' . (++$this->n) . '@example.test');
        $this->actingAs($user);

        return $user;
    }

    /** True when the check lets $role in: no abort, and not a false answer (mode 'static': called with the role). */
    private function answer(array $check, string $role): bool
    {
        [$class, $method] = $check;
        $mode = $check[2] ?? '';
        $static = $mode === 'static';
        $this->as($role);
        $m = new \ReflectionMethod($class, $method);
        try {
            $out = $static ? $m->invoke(null, $role) : $m->invoke(app($class));
        } catch (HttpException) {
            return false;
        }

        // 'gate': the check answers something else (the CEO flag); only its abort says no.
        return $mode === 'gate' || $out !== false;
    }

    /** @return array<string, bool> each check's answer for $role */
    private function answers(string $role): array
    {
        $out = [];
        foreach ([...self::MARKETING, ...self::MARKETING_OIC] as $name => $check) $out[$name] = $this->answer($check, $role);

        return $out;
    }

    public function test_the_roles_of_before_419_answer_as_before(): void
    {
        $this->assertSame(array_fill_keys(array_keys([...self::MARKETING, ...self::MARKETING_OIC]), true), $this->answers('Marketing - OIC'));
        $this->assertSame(array_fill_keys(array_keys(self::MARKETING), true) + array_fill_keys(array_keys(self::MARKETING_OIC), false), $this->answers('Marketing Staff 1'));
        $this->assertSame(array_fill_keys(array_keys(self::MARKETING), true) + array_fill_keys(array_keys(self::MARKETING_OIC), false), $this->answers('Marketing'));
        $this->assertNotContains(true, $this->answers('Data Encoder'));
        $this->assertNotContains(true, $this->answers('Data Encoder - OIC'));
    }

    #[DataProvider('roles')]
    public function test_a_new_role_answers_as_the_role_it_stands_for(string $role, string $as): void
    {
        $this->assertSame($this->answers($as), $this->answers($role));
    }

    public function test_qa_gets_in_nowhere(): void
    {
        foreach (['QA', 'Senior QA', 'QA - OIC'] as $role) $this->assertNotContains(true, $this->answers($role), $role);
    }

    #[DataProvider('roles')]
    public function test_encoding_checks_answer_as_the_role_it_stands_for(string $role, string $as): void
    {
        $viewOnly = [JntUploadController::class, 'isViewOnly'];
        $this->assertSame($this->answer($viewOnly, $as), $this->answer($viewOnly, $role));
        $user = $this->as($role);
        $ref = $this->as($as);
        $this->assertSame(Checker1Access::canEditItemAndCod($ref), Checker1Access::canEditItemAndCod($user));
        $this->assertSame(Checker1Access::showsStatusLogs($ref), Checker1Access::showsStatusLogs($user));
    }

    public function test_checklist_departments_and_marketing_head_staff(): void
    {
        $key = fn (string $role) => \App\Services\ChecklistBadge::departmentKey(null, $role);
        foreach (['Marketing - OIC', 'Marketing', 'Marketing Staff 1', 'Marketing Staff 2', 'Senior Marketing', 'Marketing Manager'] as $role) {
            $this->assertSame('marketing', $key($role), $role);
        }
        $this->assertSame('marketing assistant', $key('Marketing Assistant - OIC'));
        $this->assertSame('marketing assistant', $key('Marketing Assistant 2'));
        $this->assertSame('data encoder', $key('Data Encoder - OIC'));
        $this->assertSame('data encoder', $key('Senior Data Encoder'));
        $this->assertSame('qa', $key('Senior QA'));
        $this->assertSame('ceo', $key('CEO'));
        $this->assertSame('encoder', $key('Encoder - OIC'));
        $this->assertSame('sales', \App\Services\ChecklistBadge::departmentKey(' Sales ', 'Marketing Staff 2'), 'the profile department first');

        foreach (['Marketing', 'Marketing Staff 1', 'Marketing - OIC', 'Marketing Staff 3', 'Marketing Manager'] as $role) {
            $this->assertTrue(\App\Services\AiFollowups::isMarketingRole($role), $role);
        }
        foreach (['Marketing Assistant 1', 'Data Encoder', 'QA', 'CEO'] as $role) {
            $this->assertFalse(\App\Services\AiFollowups::isMarketingRole($role), $role);
        }
    }

    public function test_campaign_assignment_lists_every_marketing_role(): void
    {
        $add = fn (string $name, string $role) => tap($this->user($role, 'e' . (++$this->n) . '@example.test'), fn ($u) => $u->employeeProfile()->update(['name' => $name]));
        $add('Zed', 'Marketing Staff 2');
        $add('Amy', 'Marketing Manager');
        $add('Bob', 'CEO');
        $add('Cy', 'marketing  -  oic');
        $add('Dee', 'Marketing');
        $add('Eve', 'Marketing Assistant 1');
        $add('Fay', 'QA');
        $m = new \ReflectionMethod(CampaignAssignmentController::class, 'assignableEmployees');

        $this->assertSame(['Bob', 'Amy', 'Cy', 'Dee', 'Zed'], $m->invoke(null)->pluck('name')->all());
    }

    public function test_encoding_checks_of_before_419_and_qa(): void
    {
        $viewOnly = [JntUploadController::class, 'isViewOnly'];
        $this->assertTrue($this->answer($viewOnly, 'Data Encoder'));
        $this->assertTrue($this->answer($viewOnly, 'Data Encoder - OIC'));
        $this->assertTrue($this->answer($viewOnly, 'Marketing Assistant 2'));
        $this->assertFalse($this->answer($viewOnly, 'QA'));
        $this->assertFalse($this->answer($viewOnly, 'Marketing Staff 2'));

        $this->assertFalse(Checker1Access::showsStatusLogs($this->as('Data Encoder')));
        $this->assertFalse(Checker1Access::showsStatusLogs($this->as('Senior Data Encoder')));
        $this->assertTrue(Checker1Access::showsStatusLogs($this->as('Data Encoder - OIC')));
        $this->assertTrue(Checker1Access::showsStatusLogs($this->as('QA')));
        $this->assertTrue(Checker1Access::canEditItemAndCod($this->as('Marketing Assistant - OIC')));
        $this->assertTrue(Checker1Access::canEditItemAndCod($this->as('Marketing Manager')));
        $this->assertFalse(Checker1Access::canEditItemAndCod($this->as('Marketing Staff 2')));
        $this->assertFalse(Checker1Access::canEditItemAndCod($this->as('QA - OIC')));
    }
}

<?php

namespace Tests\Feature\SupplyFinance;

use App\Http\Middleware\AllowedIpMiddleware;
use App\Models\User;
use App\Support\AccessRule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Base of the Supply Finance tests (spec 364, sqlite in-memory): users and profiles by hand as the other test cases
 * do, then the real migrations of the supply tables, app_settings, the nav links and the four 364 migrations.
 * Every name, amount and number here is made up.
 */
abstract class SupplyFinanceTestCase extends TestCase
{
    public const MIGRATIONS = [
        '2026_04_10_000003_create_app_settings_table.php',
        '2026_05_18_140000_create_nav_links_and_visibility_tables.php',
        '2026_06_04_020000_create_supply_finance_tables.php',
        '2026_06_04_030000_add_supply_finance_nav_link.php',
        '2026_06_05_000000_create_supply_payment_receipts_table.php',
        '2026_11_27_294000_create_access_records_table.php',
        '2026_12_08_364000_create_supply_finance_logs_table.php',
        '2026_12_08_364100_add_soft_delete_to_supply_orders_and_payments.php',
        '2026_12_08_364200_add_order_files_to_supply_payment_receipts.php',
        '2026_12_08_364300_hide_supply_finance_nav_link_from_marketing_oic.php',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        // allowed_ip is not what these tests are about (as in the access tests).
        $this->withoutMiddleware(AllowedIpMiddleware::class);
        Storage::fake('public');
        AccessRule::forget();

        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('email')->unique();
            $t->timestamp('email_verified_at')->nullable();
            $t->string('password');
            $t->rememberToken();
            $t->timestamps();
        });
        Schema::create('employee_profiles', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->string('name')->nullable();
            $t->string('employee_code')->nullable();
            $t->string('role')->nullable();
            $t->string('department')->nullable();
            $t->string('status')->nullable();
            $t->timestamps();
        });
        // Counted by the layout (pending tasks in the nav) on every page.
        Schema::create('tasks', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->string('status')->nullable();
            $t->timestamps();
        });
        Schema::create('roles', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('guard_name')->default('web');
            $t->integer('access_level')->nullable();
            $t->timestamps();
        });

        foreach (self::MIGRATIONS as $file) {
            (require database_path("migrations/$file"))->up();
        }
    }

    /** A user with an employee profile of the given role. */
    protected function person(string $role = 'Marketing', ?string $name = null): User
    {
        static $n = 0;
        $n++;
        $user = User::create([
            'name'     => $name ?? "Test Person $n",
            'email'    => "supply{$n}@example.test",
            'password' => 'secret-password',
        ]);
        $user->employeeProfile()->update(['role' => $role]);

        return $user->fresh();
    }

    protected function ceo(): User
    {
        return $this->person('CEO', 'Test Owner');
    }

    /** A staff user (not CEO) with a grant at $level, or no grant for null. */
    protected function granted(?string $level, string $role = 'Data Encoder'): User
    {
        $user = $this->person($role);
        if ($level !== null) {
            DB::table('app_settings')->insert([
                'key' => 'supply.access.user.' . $user->id, 'value' => $level,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $user;
    }

    protected function supplier(array $over = []): int
    {
        return (int) DB::table('suppliers')->insertGetId(array_merge([
            'name' => 'Sample Supplier A', 'contact' => '0000-TEST', 'terms' => '7 days',
            'opening_balance' => 1000, 'created_at' => now(), 'updated_at' => now(),
        ], $over));
    }

    /** An order with items [[name, ordered, unit_cost, received|null], ...]; total = Σ ordered × cost. */
    protected function order(int $supplierId, string $status = 'delivered', array $items = [['Test Item One', 10, 50, null]], array $over = []): int
    {
        $total = array_sum(array_map(fn ($i) => $i[1] * $i[2], $items));
        $id = (int) DB::table('supply_orders')->insertGetId(array_merge([
            'supplier_id' => $supplierId, 'order_date' => '2026-11-02', 'status' => $status,
            'total_cost' => $total, 'created_at' => now(), 'updated_at' => now(),
        ], $over));
        foreach ($items as [$name, $qty, $cost, $rcv]) {
            DB::table('supply_order_items')->insert([
                'supply_order_id' => $id, 'item_key' => mb_strtolower($name), 'item_name' => $name,
                'ordered_qty' => $qty, 'unit_cost' => $cost, 'received_qty' => $rcv, 'line_total' => $qty * $cost,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $id;
    }

    protected function payment(int $supplierId, float $amount = 200, string $date = '2026-11-05'): int
    {
        return (int) DB::table('supply_payments')->insertGetId([
            'supplier_id' => $supplierId, 'amount' => $amount, 'paid_date' => $date,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    protected function orderFile(int $orderId, string $path = 'supply_reports/test-report.png'): int
    {
        Storage::disk('public')->put($path, 'png-bytes');

        return (int) DB::table('supply_payment_receipts')->insertGetId([
            'supply_payment_id' => null, 'supply_order_id' => $orderId, 'path' => $path,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    protected function receipt(int $paymentId, string $path = 'supply_receipts/test-receipt.png'): int
    {
        Storage::disk('public')->put($path, 'png-bytes');

        return (int) DB::table('supply_payment_receipts')->insertGetId([
            'supply_payment_id' => $paymentId, 'path' => $path, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    protected function image(string $name = 'delivery-report.png'): UploadedFile
    {
        return UploadedFile::fake()->image($name, 40, 40);
    }

    protected function logRows(array $where = []): \Illuminate\Support\Collection
    {
        return DB::table('supply_finance_logs')->where($where)->orderBy('id')->get();
    }
}

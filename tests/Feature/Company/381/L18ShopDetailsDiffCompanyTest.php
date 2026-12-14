<?php

namespace Tests\Feature\Company\S381;

require_once dirname(__DIR__) . '/368d/C/SliceCTestCase.php';

use App\Models\AppSetting;
use App\Models\PageSetting;
use App\Services\Chatbot\ShopDetails;
use App\Services\ChatbotFields;
use App\Services\OrderEncode\OrderChannels;
use App\Support\Company;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\Company\Slice368dC\SliceCTestCase;

/**
 * Spec 381 L18: chatbot:shop-details-diff builds each page's SHOP DETAILS as the company of its rows. "TELE" is a channel
 * both companies keep (spec 368m), each with its own fields; "Shop I" is incepxion's.
 */
class L18ShopDetailsDiffCompanyTest extends SliceCTestCase
{
    private function fields(string $page, string $item, ?string $host): void
    {
        $fields = ['item_name_in_jnt_dashboard' => $item, 'price' => '499', 'quantity' => '1'];
        foreach ($fields + [ShopDetails::KEY => ShopDetails::build($page, $fields)] as $key => $value) {
            PageSetting::create(['page_name' => $page, 'provider' => ChatbotFields::PROVIDER, 'key' => $key, 'value' => $value, 'active' => true]
                + ($host !== null ? ['host_scope' => $host] : []));
        }
    }

    public function test_S_381_1_L18_each_page_is_built_as_its_own_company(): void
    {
        $this->twoCompanies();
        $this->pageOf('TELE', 'likha');
        AppSetting::set(OrderChannels::settingKey('likha'), 'tele');
        AppSetting::set(OrderChannels::settingKey('incepxion'), 'tele');
        Company::flush();
        $this->fields('TELE', 'Item L', null);
        $this->fields('TELE', 'Item I', 'incepxion');
        $this->fields('Shop I', 'Item I2', 'incepxion');

        foreach (['likha', 'incepxion'] as $co) {
            Cache::flush();
            Company::as($co, fn () => Artisan::call('chatbot:shop-details-diff'));
            $this->assertStringContainsString('0 of 3 pages differ.', Artisan::output(), $co);
        }
    }
}

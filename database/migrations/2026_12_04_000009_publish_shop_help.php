<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $old = json_decode(file_get_contents(database_path('data/content-defaults.json')), true, flags: JSON_THROW_ON_ERROR)['texts'];
        $timestamps = ['created_at' => now(), 'updated_at' => now()];
        $texts = [
            'about.body' => ['租赁网为会员提供账号出租、商城购买和收益明细。出租租金按项目约定按天结算。',
                'RentHub offers account rentals, shop purchases and earnings records. Rent is paid daily according to the project terms.'],
            'support.greeting' => ['你好，我可以帮你了解出租、商城和资金操作。', 'Hi, I can help with rentals, purchases and balance questions.'],
        ];
        foreach ($texts as $key => [$source, $english]) {
            $entry = DB::table('content_sources')->where('key', $key)->where('source_text', $old[$key][0])->first();
            if ($entry !== null) {
                DB::table('content_sources')->where('key', $key)->update(['source_text' => $source, 'version' => $entry->version + 1, 'updated_at' => now()]);
                DB::table('content_translations')->where('content_key', $key)->where('language_code', 'en')->where('translation', $old[$key][1])
                    ->update(['translation' => $english, 'source_version' => $entry->version + 1, 'updated_at' => now()]);
            }
        }

        $title = ['购买后如何出租或提货？', 'How do I rent out or pick up a purchase?'];
        $body = ['付款后 30 天内可以在购买记录中按账号提交出租或提货。出租提交立即生效并按项目完整周期结算。提货需支付单个账号的提货费，之后由平台分配并交付账号。',
            'Open Purchases within 30 days of payment to rent out an account or request pickup. Rentals start immediately and run for the full project term. Pickup has a per-account fee and is fulfilled by the platform.'];
        $created = DB::table('help_articles')->insertOrIgnore(['slug' => 'shop', 'title' => $title[0], 'body' => $body[0],
            'type' => 'help_center', 'published' => true, 'sort_order' => 40] + $timestamps);
        if ($created) {
            foreach (['title' => $title, 'body' => $body] as $field => [$source, $english]) {
                $key = "help.shop.{$field}";
                DB::table('content_sources')->insertOrIgnore(['key' => $key, 'source_text' => $source, 'version' => 1] + $timestamps);
                DB::table('content_translations')->insertOrIgnore(['content_key' => $key, 'language_code' => 'en',
                    'translation' => $english, 'source_version' => 1, 'status' => 'translated'] + $timestamps);
            }
        }
    }

    public function down(): void
    {
        // Published articles may have been edited in the article center.
    }
};

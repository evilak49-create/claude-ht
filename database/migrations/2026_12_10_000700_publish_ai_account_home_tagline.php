<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const TAGLINES = [
        'zh-CN' => '出租你的AI账号，每月获超50%的收益',
        'en' => 'Rent out your AI account and earn over 50% in monthly returns',
        'hi' => 'अपना AI खाता किराये पर दें और हर महीने 50% से ज़्यादा कमाएँ',
        'es' => 'Alquila tu cuenta de IA y obtén más del 50% de rendimiento mensual',
        'ar' => 'أجّر حساب الذكاء الاصطناعي الخاص بك وحقّق عائدًا شهريًا يزيد على 50٪',
        'fr' => 'Louez votre compte IA et obtenez un rendement mensuel de plus de 50 %',
        'bn' => 'আপনার AI অ্যাকাউন্ট ভাড়া দিন এবং প্রতি মাসে ৫০%-এর বেশি আয় করুন',
        'pt' => 'Alugue sua conta de IA e ganhe mais de 50% de rendimento mensal',
        'id' => 'Sewakan akun AI Anda dan raih imbal hasil bulanan lebih dari 50%',
        'ur' => 'اپنا AI اکاؤنٹ کرائے پر دیں اور ہر ماہ 50٪ سے زیادہ منافع کمائیں',
    ];

    public function up(): void
    {
        DB::transaction(function (): void {
            $now = now();
            $key = 'home.tagline';
            $chinese = self::TAGLINES['zh-CN'];
            $languages = DB::table('content_languages')->whereIn('code', array_keys(self::TAGLINES))
                ->orderBy('code')->lockForUpdate()->get();

            DB::table('content_sources')->insertOrIgnore([
                'key' => $key, 'source_text' => '', 'version' => 0, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $source = DB::table('content_sources')->where('key', $key);
            $current = $source->lockForUpdate()->first();
            $version = $current->version;
            if ($current->source_text !== $chinese) {
                $version++;
                $source->update(['source_text' => $chinese, 'version' => $version, 'updated_at' => $now]);
            }

            $translations = [];
            foreach ($languages as $language) {
                $text = self::TAGLINES[$language->code];
                $pack = json_decode($language->pack, true, flags: JSON_THROW_ON_ERROR);
                if (($pack['intro'] ?? null) !== $text) {
                    $pack['intro'] = $text;
                    DB::table('content_languages')->where('code', $language->code)->update([
                        'pack' => json_encode($pack, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                        'pack_version' => $language->pack_version + 1,
                        'updated_at' => $now,
                    ]);
                }
                if ($language->code !== 'zh-CN') {
                    $translations[] = [
                        'content_key' => $key, 'language_code' => $language->code, 'source_version' => $version,
                        'status' => 'translated', 'translation' => $text, 'created_at' => $now, 'updated_at' => $now,
                    ];
                }
            }

            DB::table('content_translations')->upsert(
                $translations, ['content_key', 'language_code'], ['source_version', 'status', 'translation', 'updated_at'],
            );
        }, 3);
    }

    public function down(): void
    {
        // Keep the published wording and any subsequent administrator edits.
    }
};

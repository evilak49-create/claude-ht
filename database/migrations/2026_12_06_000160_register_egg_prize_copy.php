<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const COPY = [
        'zh-CN' => ['砸金蛋，免费领取奖励', '奖金'],
        'en' => ['Smash a golden egg for free rewards', 'Prize'],
        'hi' => ['सुनहरा अंडा तोड़ें और मुफ्त इनाम पाएं', 'इनाम'],
        'es' => ['Rompe un huevo dorado y recibe premios gratis', 'Premio'],
        'ar' => ['اكسر بيضة ذهبية واحصل على مكافآت مجانية', 'الجائزة'],
        'fr' => ['Cassez un œuf d’or pour gagner des récompenses gratuites', 'Prix'],
        'bn' => ['সোনার ডিম ভেঙে বিনামূল্যে পুরস্কার পান', 'পুরস্কার'],
        'pt' => ['Quebre um ovo dourado e ganhe recompensas grátis', 'Prêmio'],
        'id' => ['Pecahkan telur emas untuk mendapatkan hadiah gratis', 'Hadiah'],
        'ur' => ['سنہرا انڈا توڑیں اور مفت انعامات پائیں', 'انعام'],
    ];

    public function up(): void
    {
        $keys = ['engagement.eggFreeRewards', 'engagement.eggPrize'];
        $now = now();
        foreach (self::COPY as $code => $copy) {
            $query = DB::table('content_languages')->where('code', $code);
            $language = $query->first();
            if ($language === null) {
                continue;
            }
            $pack = json_decode($language->pack, true, flags: JSON_THROW_ON_ERROR);
            $merged = $pack + array_combine($keys, $copy);
            if ($merged !== $pack) {
                $query->update([
                    'pack' => json_encode($merged, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'pack_version' => $language->pack_version + 1,
                    'updated_at' => $now,
                ]);
            }
            if ($code === 'zh-CN') {
                foreach ($keys as $key) {
                    DB::table('content_sources')->insertOrIgnore([
                        'key' => "pack.$key", 'source_text' => $merged[$key], 'version' => 1,
                        'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
            }
        }
    }

    public function down(): void
    {
        // Retain copy that may have been edited in the admin panel.
    }
};

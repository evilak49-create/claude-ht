<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const LANGUAGES = ['zh-CN', 'en', 'hi', 'es', 'ar', 'fr', 'bn', 'pt', 'id', 'ur'];

    private const COPY = [
        'engagement.eggDailyFree' => ['每天免费砸一次', 'One free smash every day', 'हर दिन एक मुफ्त मौका', 'Un intento gratis al día', 'محاولة مجانية كل يوم', 'Un essai gratuit par jour', 'প্রতিদিন একবার বিনামূল্যে', 'Uma tentativa grátis por dia', 'Satu kesempatan gratis setiap hari', 'ہر روز ایک مفت موقع'],
        'engagement.eggFreeRules' => ['每天免费砸一次，新加坡时间 00:00 刷新，不累积。每轮首砸另外免费。', 'One free smash resets at midnight Singapore time and does not roll over. Each round also starts with a free smash.', 'सिंगापुर समय के अनुसार आधी रात को एक मुफ्त मौका मिलता है। यह अगले दिन नहीं जुड़ता। हर दौर का पहला मौका भी मुफ्त है।', 'El intento gratis diario se renueva a medianoche en Singapur y no se acumula. El primer intento de cada ronda también es gratis.', 'تتجدد المحاولة المجانية عند منتصف الليل بتوقيت سنغافورة ولا تتراكم. المحاولة الأولى في كل جولة مجانية أيضًا.', 'L’essai gratuit quotidien se renouvelle à minuit, heure de Singapour, sans être reporté. Le premier essai de chaque manche est aussi gratuit.', 'সিঙ্গাপুর সময় মধ্যরাতে দৈনিক বিনামূল্যের সুযোগ নবায়ন হয় এবং জমা হয় না। প্রতি রাউন্ডের প্রথম সুযোগও বিনামূল্যে।', 'A tentativa grátis diária é renovada à meia-noite no horário de Singapura e não acumula. A primeira tentativa de cada rodada também é grátis.', 'Kesempatan gratis harian diperbarui tengah malam waktu Singapura dan tidak bisa ditabung. Kesempatan pertama setiap putaran juga gratis.', 'روزانہ مفت موقع سنگاپور کے وقت کے مطابق آدھی رات کو تازہ ہوتا ہے اور جمع نہیں ہوتا۔ ہر راؤنڈ کا پہلا موقع بھی مفت ہے۔'],
        'engagement.eggInviteExpiry' => ['奖励入账后自动开启下一轮，本轮未用的邀请机会清零。', 'A new round starts after payout. Unused invite chances from the previous round expire.', 'इनाम मिलने के बाद नया दौर शुरू होता है। पिछले दौर के बचे हुए आमंत्रण मौके समाप्त हो जाते हैं।', 'Tras recibir el premio empieza una ronda nueva. Los intentos por invitación sin usar caducan.', 'تبدأ جولة جديدة بعد إضافة المكافأة. تنتهي فرص الدعوات غير المستخدمة من الجولة السابقة.', 'Une nouvelle manche commence après le versement. Les essais gagnés par invitation et non utilisés expirent.', 'পুরস্কার জমা হলে নতুন রাউন্ড শুরু হয়। আগের রাউন্ডের অব্যবহৃত আমন্ত্রণের সুযোগের মেয়াদ শেষ হয়।', 'Uma nova rodada começa após o crédito do prêmio. As tentativas por convite não usadas expiram.', 'Putaran baru dimulai setelah hadiah dikreditkan. Kesempatan undangan dari putaran sebelumnya yang belum dipakai akan hangus.', 'انعام جمع ہونے کے بعد نیا راؤنڈ شروع ہوتا ہے۔ پچھلے راؤنڈ کے غیر استعمال شدہ دعوتی مواقع ختم ہو جاتے ہیں۔'],
    ];

    public function up(): void
    {
        if (! Schema::hasColumn('users', 'golden_egg_daily_used_on')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->date('golden_egg_daily_used_on')->nullable();
            });
        }

        $now = now();
        foreach (self::LANGUAGES as $index => $code) {
            $query = DB::table('content_languages')->where('code', $code);
            $language = $query->first();
            if ($language === null) {
                continue;
            }
            $pack = json_decode($language->pack, true, flags: JSON_THROW_ON_ERROR);
            $merged = $pack + array_map(fn (array $copy) => $copy[$index], self::COPY);
            if ($merged !== $pack) {
                $query->update([
                    'pack' => json_encode($merged, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'pack_version' => $language->pack_version + 1,
                    'updated_at' => $now,
                ]);
            }
            if ($code === 'zh-CN') {
                foreach (array_keys(self::COPY) as $key) {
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
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('golden_egg_daily_used_on'));
    }
};

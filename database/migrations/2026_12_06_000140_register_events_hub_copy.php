<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const LANGUAGES = ['zh-CN', 'en', 'hi', 'es', 'ar', 'fr', 'bn', 'pt', 'id', 'ur'];

    private const COPY = [
        'engagement.inviteRentalTask' => ['邀请好友出租', 'Invite friends to rent out', 'दोस्तों को किराए पर देने के लिए आमंत्रित करें', 'Invita a tus amigos a alquilar sus cuentas', 'ادعُ أصدقاءك لتأجير حساباتهم', 'Invitez vos amis à mettre leur compte en location', 'বন্ধুদের অ্যাকাউন্ট ভাড়া দিতে আমন্ত্রণ জানান', 'Convide amigos para alugar suas contas', 'Undang teman untuk menyewakan akun', 'دوستوں کو اکاؤنٹ کرایے پر دینے کی دعوت دیں'],
        'engagement.inviteRentalQualification' => ['好友首次出租审核通过', 'A friend’s first rental is approved', 'दोस्त का पहला किराया अनुरोध मंज़ूर हो', 'Se aprueba el primer alquiler de un amigo', 'تتم الموافقة على أول طلب تأجير لصديق', 'La première mise en location d’un ami est approuvée', 'বন্ধুর প্রথম ভাড়ার আবেদন অনুমোদিত হয়', 'O primeiro aluguel de um amigo é aprovado', 'Pengajuan sewa pertama teman disetujui', 'دوست کی پہلی کرایے کی درخواست منظور ہو'],
        'engagement.invitePurchaseTask' => ['邀请好友购买', 'Invite friends to purchase', 'दोस्तों को खरीदारी के लिए आमंत्रित करें', 'Invita a tus amigos a comprar', 'ادعُ أصدقاءك للشراء', 'Invitez vos amis à acheter', 'বন্ধুদের কিনতে আমন্ত্রণ জানান', 'Convide amigos para comprar', 'Undang teman untuk membeli', 'دوستوں کو خریداری کی دعوت دیں'],
        'engagement.invitePurchaseQualification' => ['好友首次购买成功', 'A friend completes a first purchase', 'दोस्त अपनी पहली खरीदारी पूरी करे', 'Un amigo completa su primera compra', 'يكمل صديق أول عملية شراء له', 'Un ami termine son premier achat', 'বন্ধু প্রথম কেনাকাটা সম্পন্ন করে', 'Um amigo conclui a primeira compra', 'Teman menyelesaikan pembelian pertama', 'دوست اپنی پہلی خریداری مکمل کرے'],
        'engagement.contestPeriod' => ['第 {period} 期', 'Period {period}', 'अवधि {period}', 'Período {period}', 'الفترة {period}', 'Période {period}', 'পর্ব {period}', 'Período {period}', 'Periode {period}', 'مدت {period}'],
        'engagement.viewRankings' => ['查看排名', 'View rankings', 'रैंकिंग देखें', 'Ver clasificación', 'عرض الترتيب', 'Voir le classement', 'র‌্যাঙ্কিং দেখুন', 'Ver classificação', 'Lihat peringkat', 'درجہ بندی دیکھیں'],
        'engagement.eggChancesLabel' => ['次机会', 'Chances', 'मौके', 'Oportunidades', 'فرص', 'Chances', 'সুযোগ', 'Chances', 'Kesempatan', 'مواقع'],
        'engagement.invitedCount' => ['已邀请 {count} 人', '{count} invited', '{count} आमंत्रित', '{count} invitados', 'تمت دعوة {count}', '{count} invités', '{count} জন আমন্ত্রিত', '{count} convidados', '{count} diundang', '{count} کو دعوت دی گئی'],
        'engagement.claimTaskAmount' => ['立即领取 {amount}', 'Claim {amount} now', 'अभी {amount} लें', 'Reclamar {amount} ahora', 'استلم {amount} الآن', 'Réclamer {amount}', 'এখনই {amount} নিন', 'Resgatar {amount} agora', 'Klaim {amount} sekarang', 'ابھی {amount} وصول کریں'],
        'engagement.inviteMoreForTask' => ['还差 {count} 人，去邀请', '{count} more needed. Invite friends', '{count} और चाहिए। दोस्तों को आमंत्रित करें', 'Faltan {count}. Invita a tus amigos', 'بقي {count}. ادعُ الأصدقاء', 'Encore {count}. Invitez des amis', 'আর {count} জন প্রয়োজন। বন্ধুদের আমন্ত্রণ জানান', 'Faltam {count}. Convide amigos', 'Butuh {count} lagi. Undang teman', 'مزید {count} درکار ہیں۔ دوستوں کو دعوت دیں'],
        'engagement.taskTierOf' => ['第 {position}/{total} 档', 'Tier {position}/{total}', 'स्तर {position}/{total}', 'Nivel {position}/{total}', 'المستوى {position}/{total}', 'Palier {position}/{total}', 'ধাপ {position}/{total}', 'Nível {position}/{total}', 'Tingkat {position}/{total}', 'درجہ {position}/{total}'],
        'engagement.taskTierNumber' => ['第 {position} 档', 'Tier {position}', 'स्तर {position}', 'Nivel {position}', 'المستوى {position}', 'Palier {position}', 'ধাপ {position}', 'Nível {position}', 'Tingkat {position}', 'درجہ {position}'],
    ];

    public function up(): void
    {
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
        // Retain copy edited in the admin panel.
    }
};

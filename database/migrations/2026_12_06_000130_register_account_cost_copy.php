<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const COPY = [
        'zh-CN' => [
            'rental.accountCostShopSubtitle' => '按商城购买价计算',
            'rental.accountCostReferenceSubtitle' => '参考金额，仅用于计算收益率',
            'rental.accountCostShopPaid' => '该账号在商城的购买价为 {price}，已在购买时支付。',
            'rental.accountCostReferenceExplanation' => '准备一个符合要求的游戏账号时，可参考的大致花费。',
            'rental.accountCostFeeNotice' => '提交出租申请时，{policy}。',
            'rental.accountCostFeePolicy' => '平台不会收取这笔费用',
            'rental.accountCostAcknowledge' => '我知道了',
        ],
        'en' => [
            'rental.accountCostShopSubtitle' => 'Based on the shop purchase price',
            'rental.accountCostReferenceSubtitle' => 'Reference amount, used only to calculate the return rate',
            'rental.accountCostShopPaid' => 'The shop price for this account was {price}, paid at purchase.',
            'rental.accountCostReferenceExplanation' => 'An estimate of what it costs to obtain an eligible game account.',
            'rental.accountCostFeeNotice' => 'When you submit a rental application, {policy}.',
            'rental.accountCostFeePolicy' => 'the platform does not charge this amount',
            'rental.accountCostAcknowledge' => 'Got it',
        ],
        'hi' => [
            'rental.accountCostShopSubtitle' => 'स्टोर के खरीद मूल्य के आधार पर',
            'rental.accountCostReferenceSubtitle' => 'संदर्भ राशि, केवल प्रतिफल दर की गणना के लिए',
            'rental.accountCostShopPaid' => 'स्टोर में इस खाते का मूल्य {price} था, जिसका भुगतान खरीदते समय किया गया था।',
            'rental.accountCostReferenceExplanation' => 'योग्य गेम खाता तैयार करने में आने वाले खर्च का अनुमान।',
            'rental.accountCostFeeNotice' => 'किराए पर देने का अनुरोध भेजते समय, {policy}।',
            'rental.accountCostFeePolicy' => 'प्लेटफ़ॉर्म यह राशि नहीं लेता',
            'rental.accountCostAcknowledge' => 'समझ गया',
        ],
        'es' => [
            'rental.accountCostShopSubtitle' => 'Según el precio de compra en la tienda',
            'rental.accountCostReferenceSubtitle' => 'Importe de referencia, solo para calcular la rentabilidad',
            'rental.accountCostShopPaid' => 'El precio de esta cuenta en la tienda fue de {price} y se pagó al comprarla.',
            'rental.accountCostReferenceExplanation' => 'Coste aproximado de conseguir una cuenta de juego que cumpla los requisitos.',
            'rental.accountCostFeeNotice' => 'Al enviar una solicitud de alquiler, {policy}.',
            'rental.accountCostFeePolicy' => 'la plataforma no cobra este importe',
            'rental.accountCostAcknowledge' => 'Entendido',
        ],
        'ar' => [
            'rental.accountCostShopSubtitle' => 'حسب سعر الشراء في المتجر',
            'rental.accountCostReferenceSubtitle' => 'مبلغ مرجعي يُستخدم فقط لحساب معدل العائد',
            'rental.accountCostShopPaid' => 'كان سعر هذا الحساب في المتجر {price}، وقد دُفع عند الشراء.',
            'rental.accountCostReferenceExplanation' => 'تقدير لتكلفة الحصول على حساب لعبة يستوفي المتطلبات.',
            'rental.accountCostFeeNotice' => 'عند تقديم طلب التأجير، {policy}.',
            'rental.accountCostFeePolicy' => 'لا تفرض المنصة هذا المبلغ',
            'rental.accountCostAcknowledge' => 'فهمت',
        ],
        'fr' => [
            'rental.accountCostShopSubtitle' => 'Selon le prix d’achat en boutique',
            'rental.accountCostReferenceSubtitle' => 'Montant indicatif, utilisé uniquement pour calculer le taux de rendement',
            'rental.accountCostShopPaid' => 'Ce compte a coûté {price} en boutique et a été payé lors de l’achat.',
            'rental.accountCostReferenceExplanation' => 'Estimation du coût d’obtention d’un compte de jeu admissible.',
            'rental.accountCostFeeNotice' => 'Lorsque vous envoyez une demande de mise en location, {policy}.',
            'rental.accountCostFeePolicy' => 'la plateforme ne facture pas ce montant',
            'rental.accountCostAcknowledge' => 'Compris',
        ],
        'bn' => [
            'rental.accountCostShopSubtitle' => 'দোকানে কেনার দামের ভিত্তিতে',
            'rental.accountCostReferenceSubtitle' => 'রেফারেন্সের পরিমাণ, শুধু রিটার্নের হার হিসাব করার জন্য',
            'rental.accountCostShopPaid' => 'দোকানে এই অ্যাকাউন্টের দাম ছিল {price}, যা কেনার সময় পরিশোধ করা হয়েছে।',
            'rental.accountCostReferenceExplanation' => 'শর্ত পূরণ করে এমন একটি গেম অ্যাকাউন্ট সংগ্রহের আনুমানিক খরচ।',
            'rental.accountCostFeeNotice' => 'ভাড়ার আবেদন জমা দেওয়ার সময়, {policy}।',
            'rental.accountCostFeePolicy' => 'প্ল্যাটফর্ম এই পরিমাণ অর্থ নেয় না',
            'rental.accountCostAcknowledge' => 'বুঝেছি',
        ],
        'pt' => [
            'rental.accountCostShopSubtitle' => 'Com base no preço de compra na loja',
            'rental.accountCostReferenceSubtitle' => 'Valor de referência, usado apenas para calcular a taxa de retorno',
            'rental.accountCostShopPaid' => 'Esta conta custou {price} na loja e foi paga no momento da compra.',
            'rental.accountCostReferenceExplanation' => 'Estimativa do custo para obter uma conta de jogo que atenda aos requisitos.',
            'rental.accountCostFeeNotice' => 'Ao enviar uma solicitação de aluguel, {policy}.',
            'rental.accountCostFeePolicy' => 'a plataforma não cobra esse valor',
            'rental.accountCostAcknowledge' => 'Entendi',
        ],
        'id' => [
            'rental.accountCostShopSubtitle' => 'Berdasarkan harga beli di toko',
            'rental.accountCostReferenceSubtitle' => 'Jumlah acuan, hanya untuk menghitung tingkat imbal hasil',
            'rental.accountCostShopPaid' => 'Harga akun ini di toko adalah {price} dan telah dibayar saat pembelian.',
            'rental.accountCostReferenceExplanation' => 'Perkiraan biaya untuk mendapatkan akun game yang memenuhi syarat.',
            'rental.accountCostFeeNotice' => 'Saat Anda mengirim permohonan penyewaan, {policy}.',
            'rental.accountCostFeePolicy' => 'platform tidak mengenakan biaya ini',
            'rental.accountCostAcknowledge' => 'Mengerti',
        ],
        'ur' => [
            'rental.accountCostShopSubtitle' => 'اسٹور کی خریداری کی قیمت کے مطابق',
            'rental.accountCostReferenceSubtitle' => 'حوالہ رقم، صرف شرحِ منافع کے حساب کے لیے',
            'rental.accountCostShopPaid' => 'اسٹور میں اس اکاؤنٹ کی قیمت {price} تھی، جو خریداری کے وقت ادا کی گئی۔',
            'rental.accountCostReferenceExplanation' => 'شرائط پوری کرنے والا گیم اکاؤنٹ حاصل کرنے کی تخمینی لاگت۔',
            'rental.accountCostFeeNotice' => 'کرایے کی درخواست جمع کرواتے وقت، {policy}۔',
            'rental.accountCostFeePolicy' => 'پلیٹ فارم یہ رقم وصول نہیں کرتا',
            'rental.accountCostAcknowledge' => 'سمجھ گیا',
        ],
    ];

    public function up(): void
    {
        $now = now();
        foreach (self::COPY as $code => $defaults) {
            $query = DB::table('content_languages')->where('code', $code);
            $language = $query->first();
            if ($language === null) {
                continue;
            }

            $pack = json_decode($language->pack, true, flags: JSON_THROW_ON_ERROR);
            $merged = $pack + $defaults;
            if ($merged !== $pack) {
                $query->update([
                    'pack' => json_encode($merged, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'pack_version' => $language->pack_version + 1,
                    'updated_at' => $now,
                ]);
            }

            if ($code === 'zh-CN') {
                foreach (array_keys($defaults) as $key) {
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

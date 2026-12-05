<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $firstPurchases = DB::table('shop_orders')->selectRaw('user_id, MIN(created_at) AS qualified_at')->groupBy('user_id');
        DB::table('users')->joinSub($firstPurchases, 'purchases', 'users.id', '=', 'purchases.user_id')
            ->whereNotNull('users.inviter_id')->orderBy('purchases.qualified_at')->orderBy('users.id')
            ->select(['users.id', 'users.inviter_id', 'purchases.qualified_at'])->chunk(500, function ($members): void {
                DB::table('invitation_qualifications')->insertOrIgnore($members->map(fn ($member): array => [
                    'inviter_id' => $member->inviter_id,
                    'invitee_id' => $member->id,
                    'kind' => 'purchase',
                    'qualified_at' => $member->qualified_at,
                ])->all());
            });
    }

    public function down(): void
    {
        // Keep recorded qualifications and claims intact on rollback.
    }
};

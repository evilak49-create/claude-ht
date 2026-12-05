<?php

use App\Models\Administrator;
use App\Models\Deposit;
use App\Models\DepositMethod;
use App\Models\PaymentNetwork;
use App\Models\User;
use App\Services\ChainAddress;
use App\Services\ManualSweep;
use App\Services\PaymentDispatch;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Http;
use PragmaRX\Google2FA\Google2FA;
use Symfony\Component\Console\Input\ArgvInput;

require __DIR__.'/bootstrap.php';

$command = $argv[1] ?? '';

if ($command === 'migrate') {
    exit($app->handleCommand(new ArgvInput(['artisan', 'migrate', '--force'])));
}

$app->make(Kernel::class)->bootstrap();
$member = User::query()->firstOrCreate(['email' => 'custody-acceptance@example.invalid'], [
    'name' => 'Custody Test Member', 'password' => password_hash(bin2hex(random_bytes(24)), PASSWORD_BCRYPT),
]);

if ($command === 'setup') {
    [$network, $token, $contract, $treasury] = array_slice($argv, 2, 4);
    $confirmations = (int) ($argv[6] ?? '0');
    if (! in_array($network, ['BEP20', 'TRC20'], true) || ! in_array($token, ['USDT', 'USDC'], true)
        || ! ChainAddress::normalize($network, $treasury) || ! ChainAddress::normalize($network, $contract)
        || $confirmations < 1 || $confirmations > 64) {
        throw new RuntimeException('Invalid test network settings.');
    }
    PaymentNetwork::query()->findOrFail($network)->update([
        'enabled' => true, 'sweep_address' => ChainAddress::normalize($network, $treasury),
    ]);
    DepositMethod::query()->updateOrCreate(['network' => $network, 'token' => $token], [
        'contract' => ChainAddress::normalize($network, $contract), 'confirmations' => $confirmations, 'enabled' => true,
    ]);

    $result = Http::acceptJson()->withToken($member->issueApiToken())->timeout(20)->post(
        'http://127.0.0.1:8732/api/v1/deposits/address', compact('network', 'token'),
    );
    if (! $result->successful()) {
        throw new RuntimeException('The isolated member could not provision the test address (HTTP '.$result->status().').');
    }
    echo json_encode(['member' => $member->id] + $result->json('data'), JSON_THROW_ON_ERROR).PHP_EOL;
    exit;
}

if ($command === 'approve-sweep') {
    [$network, $token] = array_slice($argv, 2, 2);
    $admin = Administrator::query()->firstOrCreate(['email' => 'custody-operator@example.invalid'], [
        'name' => 'Custody Test Operator', 'password' => password_hash(bin2hex(random_bytes(24)), PASSWORD_BCRYPT),
    ]);
    $totp = app(Google2FA::class);
    if (blank($admin->getAppAuthenticationSecret())) {
        $admin->saveAppAuthenticationSecret($totp->generateSecretKey());
    }
    $sweep = app(ManualSweep::class);
    $preview = $sweep->snapshot($network, $token);
    if ($preview['ids'] === []) {
        echo 'No credited test funds to sweep.'.PHP_EOL;
        exit;
    }
    $batch = $sweep->submit($admin, $network, $token, $preview['fingerprint'], $totp->getCurrentOtp($admin->getAppAuthenticationSecret()));
    app(PaymentDispatch::class)->run();
    echo json_encode(['batch' => $batch, 'amount' => $preview['amount'], 'destination' => $preview['destination']], JSON_THROW_ON_ERROR).PHP_EOL;
    exit;
}

if ($command === 'dispatch') {
    app(PaymentDispatch::class)->run();
    exit;
}

if ($command === 'status') {
    echo json_encode([
        'wallet_cents' => $member->fresh()->balance_cents,
        'transfers' => Deposit::query()->where('user_id', $member->id)->orderBy('id')->get([
            'network', 'amount', 'amount_cents', 'status', 'transaction_hash', 'sweep_status', 'sweep_transaction_hash',
        ]),
    ], JSON_THROW_ON_ERROR).PHP_EOL;
    exit;
}

throw new RuntimeException('Unknown chain acceptance command.');

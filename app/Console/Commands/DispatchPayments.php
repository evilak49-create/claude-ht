<?php

namespace App\Console\Commands;

use App\Services\PaymentDispatch;
use Illuminate\Console\Command;

class DispatchPayments extends Command
{
    protected $signature = 'payments:dispatch';

    protected $description = 'Submit approved BEP20 payouts and confirmed deposit sweeps to the payment gateway';

    public function handle(PaymentDispatch $dispatch): int
    {
        $dispatch->run();

        return self::SUCCESS;
    }
}

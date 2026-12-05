<x-filament-panels::page>
    <x-filament::section>
        @include('filament.payments.withdrawal-summary', ['record' => $this->getRecord()])
    </x-filament::section>
</x-filament-panels::page>

<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">会员点击「我已转账」后的查单时间</x-slot>
        <form wire:submit="save" style="display:grid;gap:.75rem">
            <label for="deposit-timeout">超时秒数</label>
            <x-filament::input.wrapper><x-filament::input id="deposit-timeout" wire:model="timeoutSeconds" type="number" min="15" max="3600" required /></x-filament::input.wrapper>
            @error('timeoutSeconds')<p role="alert">{{ $message }}</p>@enderror
            <x-filament::button type="submit">保存</x-filament::button>
        </form>
    </x-filament::section>
</x-filament-panels::page>

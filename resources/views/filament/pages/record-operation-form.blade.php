<x-filament-panels::page>
    <form wire:submit="save" class="space-y-6">
        {{ $this->form }}
        <div class="flex flex-wrap gap-3">
            <x-filament::button type="submit">确认提交</x-filament::button>
            <x-filament::button tag="a" :href="$this->returnUrl()" color="gray" data-ops-navigate>返回</x-filament::button>
        </div>
    </form>
</x-filament-panels::page>

<dl class="ops-rental-credentials">
    @foreach ($fields as $field)
        @php($value = $values[$field['key']] ?? null)
        <div class="ops-rental-credential">
            <dt>{{ $field['label'] }}</dt>
            <dd>
                <bdi class="ops-rental-credential-value">{{ $value ?? '—' }}</bdi>
                @if (($field['copyable'] ?? true) && $value !== null && $value !== '')
                    <span class="ops-rental-copy-control" x-data="{ feedback: '', timer: null }">
                        <button type="button" aria-label="复制{{ $field['label'] }}"
                            x-on:click.stop="clearTimeout(timer); try {
                                await navigator.clipboard.writeText(@js((string) $value));
                                feedback = '已复制';
                            } catch {
                                feedback = '复制失败';
                            } timer = setTimeout(() => feedback = '', 2000)">
                            <x-filament::icon icon="heroicon-o-clipboard-document" aria-hidden="true" />
                            <span>复制</span>
                        </button>
                        <span class="ops-rental-copy-feedback" role="status" x-text="feedback"></span>
                    </span>
                @endif
            </dd>
        </div>
    @endforeach
</dl>

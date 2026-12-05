<span style="display: inline-flex; flex-direction: column; align-items: flex-start; gap: .375rem">
    @if (filled($email))
        <span>{{ $email }}</span>
    @endif
    @if ($telegram)
        <a href="https://t.me/{{ $telegram }}" target="_blank" rel="noopener noreferrer"
            x-on:click.stop aria-label="在新窗口打开 Telegram：{{ $telegram }}"
            style="display: inline-flex; align-items: center; gap: .375rem; text-decoration: underline">
            <svg aria-hidden="true" width="16" height="16" viewBox="0 0 24 24" fill="#1684b8">
                <title>Telegram</title>
                <path d="M21.7 3.4 2.8 10.7c-1.3.5-1.3 1.2-.2 1.5l4.8 1.5L18.5 6.8c.5-.3 1-.1.6.2l-9 8.2-.4 4.8c.6 0 .8-.2 1.1-.5l2.3-2.2 4.8 3.5c.9.5 1.5.3 1.7-.8l3.2-15c.3-1.3-.5-1.9-1.1-1.6Z" />
            </svg>
            <span>{{ '@'.$telegram }}</span>
        </a>
    @endif
    @if ($whatsapp)
        <a href="https://wa.me/{{ ltrim($whatsapp, '+') }}" target="_blank" rel="noopener noreferrer"
            x-on:click.stop aria-label="在新窗口打开 WhatsApp：{{ $whatsapp }}"
            style="display: inline-flex; align-items: center; gap: .375rem; text-decoration: underline">
            <svg aria-hidden="true" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#138344" stroke-width="1.8" stroke-linejoin="round">
                <title>WhatsApp</title>
                <path d="M21 11.6a9 9 0 0 1-13.2 8L3 21l1.4-4.8A9 9 0 1 1 21 11.6Z" />
                <path d="M9.3 7.5c-.2-.4-.5-.5-.8-.5-.5 0-1.2.6-1.2 1.7 0 2.8 3.9 6.7 6.7 7.2 1.2.2 2.2-.4 2.5-1.3.1-.3 0-.5-.3-.6l-1.8-.9c-.3-.2-.5-.1-.7.2l-.6.7c-1.7-.6-3-1.9-3.7-3.5l.7-.7c.2-.2.2-.4.1-.7l-.9-1.6Z" fill="#138344" stroke="none" />
            </svg>
            <span>{{ $whatsapp }}</span>
        </a>
    @endif
    @if (blank($email) && ! $telegram && ! $whatsapp)
        <span>—</span>
    @endif
</span>

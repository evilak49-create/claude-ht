<iframe
    title="{{ $message['subject'] ?: '邮件正文' }}"
    class="block w-full rounded-lg border border-gray-200 bg-white dark:border-gray-700"
    style="height: 55vh; min-height: 16rem;"
    sandbox=""
    referrerpolicy="no-referrer"
    loading="lazy"
    srcdoc="{{ \App\Services\RentalMailbox::preview($message['html']) }}"
></iframe>

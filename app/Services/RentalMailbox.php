<?php

namespace App\Services;

use App\Models\RentalApplication;
use DOMXPath;
use Generator;
use Illuminate\Support\Facades\Http;
use Masterminds\HTML5;
use RuntimeException;
use Webklex\PHPIMAP\ClientManager;

class RentalMailbox
{
    public function __construct(private readonly RentalOutlook $outlook) {}

    public function messages(RentalApplication $application): Generator
    {
        $domain = $application->rentalProject?->official_mail_domain;
        if (! $domain || ! $application->mailbox_credentials) {
            throw new RuntimeException('Mailbox access is unavailable.');
        }

        $messages = $application->mailbox_provider === 'gmail' ? $this->gmail($application, $domain) : $this->graph($application);
        foreach ($messages as $message) {
            $sender = RentalMailRules::domain($message['sender']);
            if (! RentalMailRules::matchesDomain($sender, $domain)) {
                continue;
            }
            $message['authenticated'] = self::authenticated($message['authentication'], $sender, $application->mailbox_provider);
            unset($message['authentication']);
            yield $message;
        }
    }

    public static function preview(string $html): string
    {
        $parser = new HTML5(['disable_html_ns' => true]);
        $document = $parser->loadHTML($html);
        $xpath = new DOMXPath($document);
        foreach ($xpath->query('//script | //iframe | //object | //embed | //base | //link | //meta | //comment()') as $node) {
            $node->parentNode->removeChild($node);
        }
        foreach ($xpath->query('//@*') as $attribute) {
            $name = strtolower($attribute->localName);
            if (str_starts_with($name, 'on') || in_array($name, ['href', 'action', 'formaction', 'ping', 'srcdoc', 'srcset'], true)
                || ($name === 'src' && ! preg_match('~\Adata:image/(?:png|jpeg|gif|webp);base64,~i', $attribute->value))) {
                $attribute->ownerElement->removeAttributeNode($attribute);
            }
        }

        $head = $document->getElementsByTagName('head')->item(0);
        if ($head === null) {
            $root = $document->documentElement ?? $document->appendChild($document->createElement('html'));
            $head = $document->createElement('head');
            $root->insertBefore($head, $root->firstChild);
        }
        $policy = $document->createElement('meta');
        $policy->setAttribute('http-equiv', 'Content-Security-Policy');
        $policy->setAttribute('content', "default-src 'none'; style-src 'unsafe-inline'; img-src data:; form-action 'none'; base-uri 'none'");
        $head->insertBefore($policy, $head->firstChild);

        return preg_replace('~https?://[^\s"<>]+/magic-link[^\s"<>]*~i', '[登录链接]', $parser->saveHTML($document));
    }

    public function latest(RentalApplication $application): ?array
    {
        foreach ($this->messages($application) as $message) {
            return $message;
        }

        return null;
    }

    public function invitation(RentalApplication $application): ?string
    {
        $project = $application->rentalProject;
        if (! $project || blank($project->official_invitation_pattern)) {
            return null;
        }
        foreach ($this->messages($application) as $message) {
            if (! $message['authenticated']) {
                continue;
            }
            $document = new \DOMDocument;
            if (! $message['html'] || ! @$document->loadHTML($message['html'], LIBXML_NONET)) {
                continue;
            }
            foreach ($document->getElementsByTagName('a') as $anchor) {
                $url = $anchor->getAttribute('href');
                $parts = parse_url($url);
                if (($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['pass'])
                    || ! RentalMailRules::matchesDomain(strtolower($parts['host'] ?? ''), $project->official_mail_domain)
                    || ! preg_match('~/(?:invites?|invitations?|delegation|join-team)(?:/|$)~i', $parts['path'] ?? '')) {
                    continue;
                }
                if (RentalMailRules::extract($project->official_invitation_pattern, $url) === $url) {
                    return $url;
                }
            }
        }

        return null;
    }

    private function gmail(RentalApplication $application, string $domain): Generator
    {
        $client = (new ClientManager)->make([
            'host' => 'imap.gmail.com', 'port' => 993, 'encryption' => 'ssl', 'validate_cert' => true,
            'protocol' => 'imap', 'username' => $application->account_email,
            'password' => $application->mailbox_credentials['app_password'], 'timeout' => 10,
        ]);
        $client->connect();
        try {
            $folders = $client->getConnection()->folders()->validatedData();
            $allMail = collect($folders)->search(fn (array $folder): bool => in_array('\\all', array_map('strtolower', $folder['flags']), true));
            $folder = $client->getFolderByPath($allMail === false ? 'INBOX' : $allMail, utf7: true);
            if (! $folder) {
                throw new RuntimeException('Gmail mailbox folder is unavailable.');
            }
            for ($page = 1; ; $page++) {
                $messages = $folder->query()->whereFrom($domain)->setFetchOrderDesc()->leaveUnread()->limit(20, $page)->get();
                foreach ($messages as $message) {
                    preg_match_all('/^Authentication-Results:\h*((?:[^\r\n]+|\r?\n[\t ]+)+)/mi', $message->getHeader()->raw, $headers);
                    $text = (string) $message->getTextBody();
                    yield [
                        'sender' => $message->getFrom()->first()?->mail ?? '', 'subject' => (string) $message->getSubject(),
                        'html' => $message->getHTMLBody() ?: nl2br(e($text)), 'authentication' => $headers[1],
                    ];
                }
                if ($messages->count() < 20) {
                    break;
                }
            }
        } finally {
            $client->disconnect();
        }
    }

    private function graph(RentalApplication $application): Generator
    {
        $credential = $application->mailbox_credentials;
        $token = $this->outlook->refresh($credential['refresh_token']);
        if (filled($token['refresh_token'] ?? null)) {
            $application->update(['mailbox_credentials' => ['refresh_token' => $token['refresh_token']]]);
        }
        $client = Http::acceptJson()->withToken($token['access_token'])->withoutRedirecting()->timeout(15);
        $url = RentalOutlook::GRAPH.'me/messages';
        $query = ['$select' => 'id,from,subject,body,receivedDateTime,internetMessageHeaders', '$orderby' => 'receivedDateTime desc', '$top' => 25];
        do {
            $result = $client->get($url, $query)->throw()->json();
            foreach ($result['value'] as $message) {
                $body = $message['body']['content'] ?? '';
                yield [
                    'sender' => $message['from']['emailAddress']['address'] ?? '', 'subject' => $message['subject'] ?? '',
                    'html' => ($message['body']['contentType'] ?? '') === 'html' ? $body : nl2br(e($body)),
                    'authentication' => collect($message['internetMessageHeaders'] ?? [])
                        ->filter(fn (array $header): bool => strcasecmp($header['name'], 'Authentication-Results') === 0)->pluck('value')->all(),
                ];
            }
            $url = $result['@odata.nextLink'] ?? '';
            $query = [];
        } while (str_starts_with($url, RentalOutlook::GRAPH.'me/messages?'));
    }

    private static function authenticated(array $headers, string $sender, string $provider): bool
    {
        foreach ($headers as $header) {
            if ($provider === 'gmail' && ! str_starts_with(strtolower(trim($header)), 'mx.google.com;')) {
                continue;
            }

            return preg_match('/\bdmarc\s*=\s*pass\b[^;]*\bheader\.from\s*=\s*'.preg_quote($sender, '/').'(?:\s|;|$)/i', $header) === 1;
        }

        return false;
    }
}

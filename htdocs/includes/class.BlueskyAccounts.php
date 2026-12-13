<?php

/**
 * Finding legislators' Bluesky accounts (people.bluesky), with Bluesky's public API, which needs no
 * account. Two things use it:
 *
 * - deploy/bluesky-candidates.php, which lists candidates for a person to review: accounts found by
 *   searching for each legislator's name (search()), and on their website.
 * - rs-machine's legislators task, which runs unattended, and so trusts only a legislator's own
 *   website (from_website()): the account whose handle is its domain, or else the one account it
 *   links to, either of them only if it has the legislator's name. A name search finds namesakes
 *   and impostors, so it's never used there.
 *
 * rs-machine copies this file from this repo's deploy branch. Its requests go through get(), which
 * tests override.
 */
class BlueskyAccounts
{
    const API = 'https://public.api.bsky.app/xrpc/';
    const USER_AGENT = 'RichmondSunlight/1.0 (+https://www.richmondsunlight.com/)';

    /** What Bluesky gives as the handle of an account whose handle no longer verifies. */
    const INVALID_HANDLE = 'handle.invalid';

    /**
     * @param int $pause Microseconds to wait before each API request, to stay well under the public
     *     API's rate limits
     */
    public function __construct(private readonly int $pause = 200000)
    {
    }

    /**
     * A legislator's account, as their website shows it: the account whose handle is the website's
     * domain, or else the one account that the website (its page, and its home page) links to,
     * either of them only if it has the legislator's name.
     *
     * @param array $legislator name ("Sullivan, Rip"), name_formatted, name_formal, and url
     * @return array handle (the account's handle, or null), problem (why an account that the
     *     website names wasn't taken, or null), and linked (the handles or DIDs it links to)
     */
    public function from_website(array $legislator): array
    {
        $result = ['handle' => null, 'problem' => null, 'linked' => []];
        $url = trim((string) ($legislator['url'] ?? ''));
        if ($url === '' || parse_url($url, PHP_URL_HOST) === null) {
            return $result;
        }

        $linked = $this->website_actors($url);
        $domain_did = $this->domain_did($url);
        $result['linked'] = $linked;
        if (count($linked) === 0 && $domain_did === null) {
            return $result;
        }

        $profiles = $this->profiles(array_merge($linked, $domain_did !== null ? [$domain_did] : []));

        // The website's domain is an account's handle: Bluesky has verified that they're the same.
        // It must have the legislator's name too, since a website can be a page on a platform's
        // domain (secure.ngpvan.com), whose own account that would be.
        if ($domain_did !== null && isset($profiles[$domain_did])
            && $profiles[$domain_did]['handle'] !== self::INVALID_HANDLE
            && self::name_matches($profiles[$domain_did], $legislator)) {
            $result['handle'] = strtolower($profiles[$domain_did]['handle']);
            return $result;
        }

        $accounts = array_filter(
            array_map(fn($actor) => $this->profile_for($actor, $profiles), $linked),
            fn($profile) => $profile !== null
        );
        $accounts = array_values(array_column($accounts, null, 'did'));
        if (count($accounts) === 0) {
            $result['problem'] = 'it links to ' . implode(', ', $linked) . ', which isn’t a Bluesky account';
        } elseif (count($accounts) > 1) {
            $result['problem'] = 'it links to ' . count($accounts) . ' accounts: '
                . implode(', ', array_column($accounts, 'handle'));
        } elseif ($accounts[0]['handle'] === self::INVALID_HANDLE) {
            $result['problem'] = 'it links to ' . $accounts[0]['did'] . ', whose handle doesn’t verify';
        } elseif (!self::name_matches($accounts[0], $legislator)) {
            $result['problem'] = 'it links to ' . $accounts[0]['handle'] . ', which doesn’t have their name';
        } else {
            $result['handle'] = strtolower($accounts[0]['handle']);
        }
        return $result;
    }

    /**
     * Accounts found by searching for a name (app.bsky.actor.searchActors).
     */
    public function search(string $name, int $limit = 25): array
    {
        return $this->api('app.bsky.actor.searchActors', ['q' => $name, 'limit' => $limit])['actors'] ?? [];
    }

    /**
     * Bluesky accounts (handles or DIDs) linked from a website's page, and its home page if that's a
     * different page.
     */
    public function website_actors(string $url): array
    {
        $pages = [$url];
        $parts = parse_url($url);
        if (isset($parts['scheme'], $parts['host'])) {
            $home = $parts['scheme'] . '://' . $parts['host'] . '/';
            if (rtrim($url, '/') !== rtrim($home, '/')) {
                $pages[] = $home;
            }
        }
        $found = [];
        foreach ($pages as $page) {
            $html = $this->get($page);
            if ($html === null) {
                continue;
            }
            if (preg_match_all('#bsky\.app/profile/([A-Za-z0-9.:_-]+)#', $html, $matches)) {
                foreach ($matches[1] as $actor) {
                    $actor = strtolower(rtrim($actor, '.'));
                    // A link to a bare name (bsky.app/profile/janedoe) is broken, but most likely
                    // means janedoe.bsky.social. getProfiles rejects the whole batch for one bad actor.
                    if (!str_starts_with($actor, 'did:') && !str_contains($actor, '.')) {
                        $actor .= '.bsky.social';
                    }
                    $found[$actor] = true;
                }
            }
        }
        return array_keys($found);
    }

    /**
     * The DID of the account whose handle is a website's domain (without "www."), or null.
     */
    public function domain_did(string $url): ?string
    {
        $host = self::website_host($url);
        if ($host === '') {
            return null;
        }
        $resolved = $this->api('com.atproto.identity.resolveHandle', ['handle' => $host]);
        return isset($resolved['did']) && is_string($resolved['did']) ? $resolved['did'] : null;
    }

    /**
     * Accounts' profiles (app.bsky.actor.getProfiles), by DID. Actors may be handles or DIDs; those
     * that aren't accounts are left out.
     */
    public function profiles(array $actors): array
    {
        $profiles = [];
        foreach (array_chunk(array_values(array_unique($actors)), 25) as $chunk) {
            $result = $this->api('app.bsky.actor.getProfiles', ['actors' => $chunk]);
            if ($result === null) {
                // One bad actor fails the batch, so look them up one at a time.
                $result = ['profiles' => []];
                foreach ($chunk as $actor) {
                    $one = $this->api('app.bsky.actor.getProfiles', ['actors' => [$actor]]);
                    array_push($result['profiles'], ...($one['profiles'] ?? []));
                }
            }
            foreach ($result['profiles'] ?? [] as $profile) {
                $profiles[$profile['did']] = $profile;
            }
        }
        return $profiles;
    }

    /**
     * Whether an account's display name or handle has the legislator's surname and one of their first
     * names, ignoring case, accents, spaces, and punctuation.
     */
    public static function name_matches(array $actor, array $legislator): bool
    {
        $names = self::legislator_names($legislator);
        $handle = explode('.', (string) $actor['handle'])[0];
        foreach ([self::squash($actor['displayName'] ?? ''), self::squash($handle)] as $text) {
            if ($text === '') {
                continue;
            }
            $surname = array_filter($names['surnames'], fn($s) => str_contains($text, $s));
            $first = array_filter($names['first'], fn($f) => str_contains($text, $f));
            if ($surname && $first) {
                return true;
            }
        }
        return false;
    }

    /**
     * The legislator's surnames (whole, e.g. "carrollfoy", and the last word, "foy") and first names
     * (from name_formatted, people.name, and name_formal, with nicknames), squashed.
     */
    public static function legislator_names(array $legislator): array
    {
        $suffixes = ['jr', 'sr', 'ii', 'iii', 'iv'];
        [$surname, $given] = array_map(trim(...), explode(',', (string) $legislator['name'], 2)) + [1 => ''];
        $surnames = [self::squash($surname)];
        $words = preg_split('/[\s-]+/', $surname);
        $surnames[] = self::squash(end($words));

        $formatted = preg_replace('/^(Del|Sen)\.?\s+|\s*\(.*\)\s*$/', '', (string) ($legislator['name_formatted'] ?? ''));
        $formal = preg_replace('/,?\s*(Jr|Sr|II|III|IV)\.?$/', '', (string) ($legislator['name_formal'] ?? ''));
        $first = [];
        foreach (preg_split('/[\s"\'()]+/', $given . ' ' . $formatted . ' ' . $formal) as $word) {
            $word = self::squash($word);
            // Not initials, suffixes, or the surname itself.
            if (strlen($word) >= 3 && !in_array($word, $suffixes, true) && !in_array($word, $surnames, true)
                && !str_contains($surnames[0], $word)) {
                $first[] = $word;
            }
        }
        return [
            'surnames' => array_values(array_unique(array_filter($surnames))),
            'first' => array_values(array_unique($first)),
        ];
    }

    /**
     * The names to search for: "Rip Sullivan" from "Del. Rip Sullivan (D-Arlington)", and
     * "Richard Sullivan"-style names from people.name ("Sullivan, Rip"), when different.
     */
    public static function search_names(array $legislator): array
    {
        $names = [];
        $formatted = preg_replace('/^(Del|Sen|Delegate|Senator)\.?\s+/', '', (string) $legislator['name_formatted']);
        $names[] = trim(preg_replace('/\s*\(.*\)\s*$/', '', $formatted));
        $parts = array_map(trim(...), explode(',', (string) $legislator['name'], 2));
        if (count($parts) === 2) {
            $first = explode(' ', $parts[1])[0];
            $names[] = $first . ' ' . $parts[0];
        }
        $unique = [];
        foreach ($names as $name) {
            $unique[mb_strtolower($name)] = $name;
        }
        return array_values($unique);
    }

    /**
     * Lowercase ASCII letters only: "Vásquez Luna" becomes "vasquezluna". With PHP's intl extension
     * if it's there; otherwise (as in Docker and on rs-machine) by removing accents from Latin
     * letters, by way of their HTML entities ("á" is "&aacute;").
     */
    public static function squash(string $text): string
    {
        if (function_exists('transliterator_transliterate')) {
            $ascii = (string) transliterator_transliterate('Any-Latin; Latin-ASCII; Lower()', $text);
        } else {
            $ascii = strtolower(preg_replace(
                '/&([a-z]{1,2})(acute|grave|circ|tilde|uml|ring|cedil|slash|caron|strok|dot|ogon|macr|breve|dblac|lig);/i',
                '$1',
                htmlentities($text, ENT_QUOTES | ENT_HTML5, 'UTF-8')
            ));
            $ascii = preg_replace('/&[a-z0-9#]+;/i', '', $ascii);
        }
        return preg_replace('/[^a-z]/', '', $ascii);
    }

    /** A website's domain, without "www.": a handle that it might be. */
    public static function website_host(string $url): string
    {
        return preg_replace('/^www\./', '', strtolower((string) parse_url($url, PHP_URL_HOST)));
    }

    /**
     * The profile of an actor (a handle or a DID), among profiles by DID, or null.
     */
    private function profile_for(string $actor, array $profiles): ?array
    {
        if (isset($profiles[$actor])) {
            return $profiles[$actor];
        }
        foreach ($profiles as $profile) {
            if (strcasecmp((string) $profile['handle'], $actor) === 0) {
                return $profile;
            }
        }
        return null;
    }

    /**
     * A request to Bluesky's public API, decoded, or null if it failed.
     */
    public function api(string $method, array $params): ?array
    {
        // getProfiles takes `actors` repeated, not actors[]=.
        $query = [];
        foreach ($params as $key => $value) {
            foreach ((array) $value as $v) {
                $query[] = rawurlencode($key) . '=' . rawurlencode((string) $v);
            }
        }
        if ($this->pause > 0) {
            usleep($this->pause);
        }
        $body = $this->get(self::API . $method . '?' . implode('&', $query));
        $decoded = $body === null ? null : json_decode($body, true);
        return is_array($decoded) ? $decoded : null;
    }

    /**
     * A page's body, or null if it couldn't be gotten (including a 4xx or 5xx response).
     */
    protected function get(string $url): ?string
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_USERAGENT => self::USER_AGENT,
        ]);
        $body = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if ($body === false || $status >= 400) {
            return null;
        }
        return (string) $body;
    }
}

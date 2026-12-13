<?php

use PHPUnit\Framework\TestCase;

/**
 * BlueskyAccounts serving saved responses: web pages by URL, and Bluesky's API as it answers
 * resolveHandle (a DID, or a 400) and getProfiles (the profiles, or a 400 for the whole batch if
 * any actor isn't an account).
 */
final class FakeBlueskyAccounts extends BlueskyAccounts
{
    /** @var string[] Every URL requested. */
    public array $requested = [];

    /**
     * @param array $pages Page bodies, by URL
     * @param array $profiles Profiles (did, handle, displayName), each an account
     * @param array $domains DIDs, by the handle (domain) that resolves to them
     */
    public function __construct(private array $pages = [], private readonly array $profiles = [], private array $domains = [])
    {
        parent::__construct(0);
    }

    protected function get(string $url): ?string
    {
        $this->requested[] = $url;
        if (!str_starts_with($url, self::API)) {
            return $this->pages[$url] ?? null;
        }
        [$method, $query] = explode('?', substr($url, strlen(self::API)), 2) + [1 => ''];
        $params = [];
        foreach (explode('&', $query) as $pair) {
            [$key, $value] = array_map(rawurldecode(...), explode('=', $pair, 2)) + [1 => ''];
            $params[$key][] = $value;
        }
        if ($method === 'com.atproto.identity.resolveHandle') {
            $did = $this->domains[$params['handle'][0]] ?? null;
            return $did === null ? null : json_encode(['did' => $did]);
        }
        if ($method === 'app.bsky.actor.getProfiles') {
            $found = [];
            foreach ($params['actors'] as $actor) {
                $match = array_values(array_filter(
                    $this->profiles,
                    fn($p) => $p['did'] === $actor || strcasecmp($p['handle'], $actor) === 0
                ));
                if (count($match) === 0) {
                    return null;
                }
                $found[] = $match[0];
            }
            return json_encode(['profiles' => $found]);
        }
        return null;
    }
}

class BlueskyAccountsTest extends TestCase
{
    private const string SITE = 'https://www.janedoe.com/about/';
    private const string HOME = 'https://www.janedoe.com/';

    private function legislator(array $changes = []): array
    {
        return $changes + [
            'name' => 'Doe, Jane',
            'name_formatted' => 'Del. Jane Doe (D-Richmond)',
            'name_formal' => 'Jane Q. Doe',
            'url' => self::SITE,
        ];
    }

    private function profile(string $did, string $handle, string $name): array
    {
        return ['did' => $did, 'handle' => $handle, 'displayName' => $name];
    }

    private function link(string $actor): string
    {
        return '<a href="https://bsky.app/profile/' . $actor . '">Bluesky</a>';
    }

    public function testTheOneAccountItsWebsiteLinksToIsTaken(): void
    {
        $bluesky = new FakeBlueskyAccounts(
            [self::SITE => '<p>Follow me: ' . $this->link('JaneDoe.bsky.social') . '</p>'],
            [$this->profile('did:plc:jane', 'janedoe.bsky.social', 'Jane Doe')]
        );
        $result = $bluesky->from_website($this->legislator());
        $this->assertSame('janedoe.bsky.social', $result['handle']);
        $this->assertNull($result['problem']);
    }

    public function testALinkOnTheHomePageCountsToo(): void
    {
        $bluesky = new FakeBlueskyAccounts(
            [self::SITE => '<p>About me</p>', self::HOME => $this->link('did:plc:jane')],
            [$this->profile('did:plc:jane', 'jane.example.org', 'Del. Jane Doe')]
        );
        $this->assertSame('jane.example.org', $bluesky->from_website($this->legislator())['handle'], 'The handle comes from Bluesky, not the link.');
    }

    public function testAnAccountWhoseHandleIsTheWebsitesDomainIsTaken(): void
    {
        // Even though the site links to the party's account too.
        $bluesky = new FakeBlueskyAccounts(
            [self::SITE => $this->link('vademocrats.org')],
            [$this->profile('did:plc:jane', 'janedoe.com', 'Jane Doe'), $this->profile('did:plc:party', 'vademocrats.org', 'Virginia Democrats')],
            ['janedoe.com' => 'did:plc:jane']
        );
        $this->assertSame('janedoe.com', $bluesky->from_website($this->legislator())['handle']);
    }

    public function testAPlatformsOwnAccountIsntTaken(): void
    {
        // A fundraising page on a platform's domain, which is the platform's handle.
        $url = 'https://secure.ngpvan.com/abc123';
        $bluesky = new FakeBlueskyAccounts(
            [$url => '<form></form>', 'https://secure.ngpvan.com/' => $this->link('ngpvan.com')],
            [$this->profile('did:plc:van', 'secure.ngpvan.com', 'NGP VAN')],
            ['secure.ngpvan.com' => 'did:plc:van']
        );
        $result = $bluesky->from_website($this->legislator(['url' => $url]));
        $this->assertNull($result['handle']);
    }

    public function testAnAccountWithoutTheirNameIsntTaken(): void
    {
        $bluesky = new FakeBlueskyAccounts(
            [self::SITE => $this->link('vademocrats.org')],
            [$this->profile('did:plc:party', 'vademocrats.org', 'Virginia Democrats')]
        );
        $result = $bluesky->from_website($this->legislator());
        $this->assertNull($result['handle']);
        $this->assertStringContainsString('vademocrats.org, which doesn’t have their name', $result['problem']);
    }

    public function testAWebsiteThatLinksToSeveralAccountsGetsNone(): void
    {
        $bluesky = new FakeBlueskyAccounts(
            [self::SITE => $this->link('janedoe.bsky.social') . $this->link('janedoeforvirginia.bsky.social')],
            [
                $this->profile('did:plc:jane', 'janedoe.bsky.social', 'Jane Doe'),
                $this->profile('did:plc:campaign', 'janedoeforvirginia.bsky.social', 'Jane Doe for Virginia'),
            ]
        );
        $result = $bluesky->from_website($this->legislator());
        $this->assertNull($result['handle']);
        $this->assertStringContainsString('2 accounts', $result['problem']);
    }

    public function testTwoLinksToTheSameAccountAreOne(): void
    {
        $bluesky = new FakeBlueskyAccounts(
            [self::SITE => $this->link('janedoe.bsky.social') . $this->link('did:plc:jane'), self::HOME => $this->link('janedoe.bsky.social')],
            [$this->profile('did:plc:jane', 'janedoe.bsky.social', 'Jane Doe')]
        );
        $this->assertSame('janedoe.bsky.social', $bluesky->from_website($this->legislator())['handle']);
    }

    public function testALinkToNoAccountIsAProblem(): void
    {
        $bluesky = new FakeBlueskyAccounts([self::SITE => $this->link('janedoe')]);
        $result = $bluesky->from_website($this->legislator());
        $this->assertNull($result['handle']);
        $this->assertSame(['janedoe.bsky.social'], $result['linked'], 'A bare name means .bsky.social.');
        $this->assertStringContainsString('isn’t a Bluesky account', $result['problem']);
    }

    public function testAnAccountWhoseHandleDoesntVerifyIsntTaken(): void
    {
        $bluesky = new FakeBlueskyAccounts(
            [self::SITE => $this->link('did:plc:jane')],
            [$this->profile('did:plc:jane', 'handle.invalid', 'Jane Doe')]
        );
        $result = $bluesky->from_website($this->legislator());
        $this->assertNull($result['handle']);
        $this->assertStringContainsString('doesn’t verify', $result['problem']);
    }

    public function testNoWebsiteOrNoLinksIsNoAccountAndNoProblem(): void
    {
        $bluesky = new FakeBlueskyAccounts();
        $this->assertSame(['handle' => null, 'problem' => null, 'linked' => []], $bluesky->from_website($this->legislator(['url' => null])));
        $this->assertSame([], $bluesky->requested, 'Without a website, nothing is requested.');

        // A share link isn't a profile.
        $bluesky = new FakeBlueskyAccounts([self::SITE => '<a href="https://bsky.app/intent/compose?text=hi">Share</a>']);
        $this->assertSame(['handle' => null, 'problem' => null, 'linked' => []], $bluesky->from_website($this->legislator()));
    }

    public function testNames(): void
    {
        $legislator = ['name' => 'Sullivan, Rip', 'name_formatted' => 'Del. Rip Sullivan (D-Arlington)', 'name_formal' => 'Richard C. Sullivan, Jr.'];
        $this->assertTrue(BlueskyAccounts::name_matches(['handle' => 'ripsullivan.bsky.social'], $legislator));
        $this->assertTrue(BlueskyAccounts::name_matches(['handle' => 'x.bsky.social', 'displayName' => 'Richard Sullivan'], $legislator));
        $this->assertFalse(BlueskyAccounts::name_matches(['handle' => 'sullivan.bsky.social', 'displayName' => 'Pat Sullivan'], $legislator));

        $accented = ['name' => 'Vásquez Luna, María', 'name_formatted' => 'Del. María Vásquez Luna (D-Fairfax)'];
        $this->assertTrue(BlueskyAccounts::name_matches(['handle' => 'x.bsky.social', 'displayName' => 'Maria Luna'], $accented));

        $this->assertSame(['Rip Sullivan'], BlueskyAccounts::search_names($legislator));
        $this->assertSame('janedoe.com', BlueskyAccounts::website_host('https://WWW.JaneDoe.com/about'));
    }
}

<?php

/**
 * Renders full HTML pages by assembling templates and outputting the result.
 */
class Page
{
    public $template;
    public $browser_title;
    public $page_title;
    public $page_body;
    public $page_sidebar;
    public $html_head;
    public $site_section;
    public $body_tag;

    # The year of the session the page is about, if it's about only one, for which the page is
    # complete and found (or, for a former legislator's page, the year of their last-relevant
    # session, i.e., the year they left office). A page about a session that's long over
    # may be cached for much longer.
    public $session_year;

    # A sentence or two about the page, as plain text, for search engines' results and for links
    # to it shared elsewhere. See meta_description().
    public $description;

    protected $output;

    /**
     * Build the page and send it to the browser.
     *
     * @return bool True when processing completes.
     */
    public function process()
    {
        Page::assemble();
        Page::display();

        return true;
    }

    /**
     * Populate template placeholders with content and prepare the rendered output.
     *
     * @return bool True when the template is successfully assembled.
     */
    public function assemble()
    {

        # We use at least two templates -- the standard ("new") template, and the "help" template.
        if (empty($this->template) || ($this->template == 'default')) {
            $this->template = 'new';
        }

        # The cache key includes when the template (and the legislators menu that it includes, which
        # is regenerated on deploy) last changed, so that a deploy doesn't leave the old template
        # cached, out of step with the new CSS.
        $template_file = __DIR__ . '/templates/' . $this->template . '.inc.php';
        $modified = filemtime($template_file);
        if ($this->template == 'new') {
            $modified = max($modified, filemtime(__DIR__ . '/templates/legislators.html'));
        }
        $cache_key = 'template-' . $this->template . '-' . (int) $modified;

        if (MEMCACHED_SERVER != '') {
            # Connect to Memcached.
            $mc = new Memcached();
            $mc->addServer(MEMCACHED_SERVER, MEMCACHED_PORT);

            # Try to retrieve this template from Memcached.
            $result = $mc->get($cache_key);
            if ($mc->getResultCode() == Memcached::RES_SUCCESS) {
                $page = unserialize($result);
            }
        }

        # The template isn't in Memcached, so get it from the filesystem.
        if (!isset($page)) {
            # Get the contents of the template.
            ob_start();
            include $template_file;
            $page = ob_get_contents();

            # Cache this template, with a 24-hour expiration date.
            if (MEMCACHED_SERVER != '') {
                $mc->set($cache_key, serialize($page), (60 * 60 * 24));
            }
        }

        # Establish the full browser title.
        if (empty($this->page_title)) {
            $browser_title = 'Richmond Sunlight » Tracking the Virginia General Assembly';
        } else {
            if (isset($this->browser_title)) {
                $this->browser_title = 'Richmond Sunlight » ' . $this->browser_title;
            } else {
                $this->browser_title = 'Richmond Sunlight » ' . $this->page_title;
            }
            # If a right angle quote is used in the title, show only the
            # content to the left of it.
            $end_bit = mb_stristr($this->page_title, '»');
            if ($end_bit !== false) {
                $this->page_title = str_replace('» ', '', $end_bit);
            }
        }

        # Create the account header.
        if (isset($_SESSION['registered']) && ($_SESSION['registered'] == 'y')) {
            $account = '<a href="/account/">Profile</a> | <a href="/account/logout/">Log Out</a>';
        } else {
            $account = '<a href="/account/register/">Register</a> | <a href="/account/login/">Log In</a>';
        }

        # Mark the body tag with the ID corresponding to the current site section. (This is used by
        # the CSS to highlight the current section in the menu.)
        if (!empty($this->site_section)) {
            $this->body_tag ??= '';
            $this->body_tag .= ' id="body-' . $this->site_section . '"';
        }

        /*
         * The "Your Bill Portfolio" tab: the logged-in user's portfolios and their bills, from the
         * database (see Portfolio::sidebar_html()). The template shows the tab if it has anything.
         */
        $portfolio_list = '';
        if (!empty($_SESSION['id']) && isset($GLOBALS['db']) && $GLOBALS['db'] instanceof mysqli) {
            $user = get_user();
            if (Portfolio::can_use($user)) {
                $portfolio_list = Portfolio::sidebar_html((int) $user['id']);
            }
        }
        $page = str_replace('<div id="portfolio-list"></div>', '<div id="portfolio-list">' . $portfolio_list . '</div>', $page);

        /*
         * By default, the page header says that the legislature is not in sesssion. But if they
         * are in session, modify the header to say so.
         */
        if (IN_SESSION == true) {
            $page = str_replace('Assembly is not in session', 'Assembly is now in session', $page);
        }

        # Step through and replace each variable in the template with the
        # contents of the page.
        $page = str_replace('%browser_title%', (string) $this->browser_title, $page);
        $page = str_replace('%page_title%', (string) $this->page_title, $page);
        $page = str_replace('%page_body%', (string) $this->page_body, $page);
        if (!isset($this->page_sidebar) || empty($this->page_sidebar)) {
            if (empty($this->html_head)) {
                $this->html_head = '';
            }
            $this->html_head .= "\r\t" . '<style>' . "\r\t\t" . '#sidebar { display: none; }'
                . "\r\t\t" . '@media screen and (min-width: 901px) { #content { width: 62em; } }'
                . "\r\t" . '</style>';
            $page = str_replace('%page_sidebar%', '', $page);
        } else {
            $page = str_replace('%page_sidebar%', $this->page_sidebar, $page);
        }
        # Give every page a canonical URL, unless it has named its own (as day, video, and places
        # pages do), so that search engines index each page at one address. A page that isn't
        # found doesn't get one.
        if (stripos((string) $this->html_head, 'rel="canonical"') === false && http_response_code() === 200) {
            $canonical = self::canonical_url($_SERVER['REQUEST_URI'] ?? null);
            if ($canonical !== null) {
                $this->html_head .= "\n" . '<link rel="canonical" href="' . htmlspecialchars($canonical) . '">';
            }
        }
        # Describe the page, unless it has described itself in its own HTML.
        $description = self::meta_description($this->description);
        if ($description !== null) {
            $description = htmlspecialchars($description);
            if (stripos((string) $this->html_head, 'name="description"') === false) {
                $this->html_head .= "\n" . '<meta name="description" content="' . $description . '">';
            }
            if (stripos((string) $this->html_head, 'property="og:description"') === false) {
                $this->html_head .= "\n" . '<meta property="og:description" content="' . $description . '">';
            }
        }
        $page = str_replace('%html_head%', (string) $this->html_head, $page);
        $page = str_replace('%asset_version%', self::asset_version(), $page);
        $page = str_replace('%account%', $account, $page);
        if (isset($this->body_tag)) {
            $page = str_replace('%body_tag%', $this->body_tag, $page);
        } else {
            $page = str_replace('%body_tag%', '', $page);
        }

        # See if we have any recommended bills and, if so, insert a promo for them.
        $user = new User();
        $bills = $user->recommended_bills();
        if ($bills != false) {
            $recommended_bills = 'We have <a href="/recommended-bills/">' . count($bills)
                . ' bill recommendations</a> for you.';
        } else {
            $user->get();
            if (empty($user->data['house_district_id']) || empty($user->data['senate_district_id'])) {
                $recommended_bills = 'Who’s your legislator? <a href="/your-legislators/">Look it up now!</a>';
            } else {
                $recommended_bills = '';
            }
        }
        $page = str_replace('%recommended_bills%', $recommended_bills, $page);

        # Make this variable accessible to the whole class.
        $this->output = $page;
        unset($page);

        return true;
    }

    /**
     * Send the assembled page contents to the browser.
     *
     * @return bool True on success.
     */
    public function display()
    {
        # Pages for anybody with a session (who has logged in, or commented, tagged, or voted in a
        # poll) may be personalized, so mustn't be cached. Anybody else gets the same page, which
        # Cloudflare may keep for 10 minutes, while browsers check back for a new one each time.
        # Nor may the admin pages (behind Basic Auth, which Cloudflare's cache doesn't heed).
        if (session_status() === PHP_SESSION_ACTIVE || str_starts_with((string) ($_SERVER['REQUEST_URI'] ?? ''), '/admin/')) {
            header('Cache-Control: private, no-store');
        } elseif ($this->is_archival()) {
            # A page about a session that's long over doesn't change, so Cloudflare may keep it
            # for a week. That keeps crawlers working through old bills off of the server.
            header('Cache-Control: public, max-age=0, s-maxage=604800, stale-while-revalidate=604800');
        } else {
            # Cloudflare may also serve a page for a while after those 10 minutes, while it fetches a
            # new copy, so long as the legislature isn't in session and bills aren't changing daily.
            $stale = (IN_SESSION == true) ? 600 : 86400;
            header('Cache-Control: public, max-age=0, s-maxage=600, stale-while-revalidate=' . $stale);
        }
        # With an Expires header of its own, a page is left alone by mod_expires, which would
        # otherwise add a second "max-age=0" to the Cache-Control header.
        header('Expires: ' . gmdate('D, d M Y H:i:s') . ' GMT');

        # Send the completed page to the browser by clearing the buffer and echoing
        # its previously-saved contents.
        ob_end_clean();

        echo $this->output;

        return true;
    }

    /**
     * Whether the page is about a session that's long over. Last year's sessions don't count,
     * since a special session may still be under way, and continued bills, video, and the
     * governor's actions can still arrive for them.
     *
     * @return bool True if the page's session ended before last year.
     */
    public function is_archival()
    {
        if (empty($this->session_year) || !is_numeric($this->session_year)) {
            return false;
        }

        return (int) $this->session_year < (SESSION_YEAR - 1);
    }

    /**
     * The canonical URL of a page requested at this URI: on the production host, whichever host
     * it was requested from (so staging's pages name production's), with a trailing slash, and
     * without a query string. Every page's URL ends in a slash, and none of them is a different
     * page with a query string (those that use one, like the address lookup or a video's start
     * time, show the same page, or a personal one). The path is already lowercase: .htaccess
     * redirects any that isn't.
     *
     * @param string|null $request_uri The request's URI, as in $_SERVER['REQUEST_URI'].
     * @return string|null The URL, or null for a request that wasn't for a rewritten page URL
     *     (such as /vote.php?...), whose canonical URL can't be known from the request alone.
     */
    public static function canonical_url(?string $request_uri): ?string
    {
        $path = parse_url((string) $request_uri, PHP_URL_PATH);
        if (!is_string($path) || $path === '' || $path[0] !== '/' || str_contains($path, '//')) {
            return null;
        }

        // A file name, rather than a page's URL.
        if (preg_match('/\.[^\/]*$/', $path)) {
            return null;
        }

        if (!str_ends_with($path, '/')) {
            $path .= '/';
        }

        return 'https://www.richmondsunlight.com' . $path;
    }

    /**
     * Structured data (https://schema.org/) for a page's head, as a JSON-LD script. JSON_HEX_TAG
     * keeps any "</script>" in the data from ending the script early.
     *
     * @param array<string, mixed> $data Without its "@context," which is added.
     */
    public static function json_ld(array $data): string
    {
        return "\n" . '<script type="application/ld+json">'
            . json_encode(
                ['@context' => 'https://schema.org'] + $data,
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG
            )
            . '</script>';
    }

    /**
     * A page's description, made fit for a meta description: plain text on one line, no longer
     * than search engines show (about 155 characters), cut at a word, with an ellipsis, if it's
     * longer.
     *
     * @param string|null $text The description, which may have HTML in it, and line breaks.
     * @return string|null The description, not yet escaped for HTML, or null if there's none.
     */
    public static function meta_description(?string $text): ?string
    {
        $text = html_entity_decode(strip_tags((string) $text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim(preg_replace('/\s+/u', ' ', $text));
        if ($text === '') {
            return null;
        }

        $limit = 155;
        if (mb_strlen($text) <= $limit) {
            return $text;
        }

        // Cut at the last space that leaves room for the ellipsis, and drop any punctuation that
        // the cut leaves at the end.
        $cut = mb_substr($text, 0, $limit);
        $space = mb_strrpos($cut, ' ');
        if ($space !== false && $space > $limit / 2) {
            $cut = mb_substr($cut, 0, $space);
        }

        return rtrim($cut, " ,;:.-–—(") . '…';
    }

    /**
     * A version for the URLs of the site's stylesheets and its own scripts (those in js/, not
     * js/vendor/), which changes whenever one of them changes. Browsers cache them (see
     * .htaccess), so this makes them fetch them again after a deploy changes them. It's a hash of
     * when they changed, rather than the time itself, because the security scan flags timestamps
     * in pages.
     */
    public static function asset_version(): string
    {
        $root = dirname(__DIR__);
        $files = array_merge(
            glob($root . '/css/*.css') ?: [],
            glob($root . '/css/new/*.css') ?: [],
            glob($root . '/js/*.js') ?: []
        );
        return substr(md5(implode(',', array_map(filemtime(...), $files))), 0, 8);
    }
}

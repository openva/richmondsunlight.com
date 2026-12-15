<?php

/**
 * News articles about bills, as bill pages and day pages show them: the most recent few as cards
 * (each with its picture, its publication and date, its headline, and its description), and the
 * rest as a list of links.
 *
 * Articles come from bills_news, by way of the API. rs-machine's articles task finds them in
 * Virginia publications' feeds, and its ArticleCards gives them their pictures (a copy, cropped to
 * 16:9, on downloads.richmondsunlight.com) and descriptions, from the Open Graph tags on their
 * pages, or from their feeds. An article without a picture gets a card without one.
 */
class NewsCards
{
    /** How many articles are shown as cards; the rest are listed. */
    public const int CARDS = 4;

    /**
     * The articles' HTML.
     *
     * @param array $articles Each one's title, url, publication, and date, and maybe its image and
     *                        description, as arrays or objects (as the API's JSON decodes), newest
     *                        first
     * @param ?callable $extra Given an article (as an array), returns more HTML to show with it
     * @return string
     */
    public static function html(array $articles, ?callable $extra = null): string
    {
        $articles = array_map(fn($article) => (array) $article, array_values($articles));

        $html = '
		<ul class="news-cards">';
        foreach (array_slice($articles, 0, self::CARDS) as $article) {
            $html .= self::card($article, $extra === null ? '' : $extra($article));
        }
        $html .= '
		</ul>';

        $rest = array_slice($articles, self::CARDS);
        if (count($rest) > 0) {
            $html .= '
		<ul class="news-more">';
            foreach ($rest as $article) {
                $html .= '
			<li><a href="' . self::escape($article['url']) . '">' . self::title($article) . '</a>
				<span class="news-source">' . self::escape($article['publication']) . ', '
                    . self::date($article) . '</span>'
                    . ($extra === null ? '' : $extra($article)) . '</li>';
            }
            $html .= '
		</ul>';
        }

        return $html;
    }

    /**
     * An article's card. The whole card is its headline's link, which is stretched over it (see
     * .news-card in page-elements.css), so that there's one link per article, not three.
     */
    private static function card(array $article, string $extra): string
    {
        $image = self::image($article['image'] ?? null);
        $description = trim((string) ($article['description'] ?? ''));

        return '
			<li class="news-card' . ($image === null ? ' news-card-text-only' : '') . '">'
            . ($image === null ? '' : '
				<img class="news-card-image" src="' . self::escape($image) . '" alt="" width="200" height="113" loading="lazy">') . '
				<div class="news-card-text">
					<p class="news-source">' . self::escape($article['publication']) . ' · <time datetime="'
            . self::escape($article['date']) . '">' . self::date($article) . '</time></p>
					<h3 class="news-card-title"><a href="' . self::escape($article['url']) . '">' . self::title($article) . '</a></h3>'
            . ($description === '' ? '' : '
					<p class="news-card-description">' . self::escape($description) . '</p>')
            . $extra . '
				</div>
			</li>';
    }

    /**
     * A picture's URL, if it's one to show: on HTTPS, or (for the test fixtures) on this site.
     */
    private static function image(?string $url): ?string
    {
        if ($url === null || $url === '') {
            return null;
        }
        if (str_starts_with($url, 'https://') || (str_starts_with($url, '/') && !str_starts_with($url, '//'))) {
            return $url;
        }

        return null;
    }

    /**
     * An article's headline, as HTML. Feeds give headlines with entities (&#8217;), which are
     * decoded, so that they're not shown as written, and could give them markup (<em>), which is
     * removed: only what looks like a tag, so that "<$50" stays.
     */
    private static function title(array $article): string
    {
        $title = html_entity_decode((string) $article['title'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $title = preg_replace('#</?[a-z][a-z0-9]*\b[^>]*>#i', '', $title) ?? $title;

        return self::escape(trim($title));
    }

    private static function date(array $article): string
    {
        return date('F j, Y', strtotime((string) $article['date']));
    }

    private static function escape(?string $text): string
    {
        return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
    }
}

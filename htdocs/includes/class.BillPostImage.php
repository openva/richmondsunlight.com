<?php

/**
 * The picture on a post to Bluesky about a bill (see BillPosts and docs/bluesky.md), in its link
 * card, which says what there isn't room for in the post's 300 characters: what was done, how each
 * party voted, what the bill is (its catch line and summary), who its patron is, and how far it
 * has come, from its first committee to the governor.
 *
 * It's drawn from what the post stored when it was chosen (its candidate, with details() from
 * BillPosts), so it shows the bill as it was then. bluesky-image.php serves it, at
 * /bluesky/{id}.png, for rs-machine to upload with the post.
 *
 *     $png = (new BillPostImage($candidate))->png();
 */
class BillPostImage
{
    /** Bluesky shows a link card's picture at 1.91:1. */
    public const WIDTH = 1200;
    public const HEIGHT = 630;

    private const int MARGIN = 60;
    private const int LEFT_WIDTH = 700;
    private const int RIGHT_X = 820;

    /** The site's colors. */
    private const array COLORS = [
        'background' => [244, 238, 229],
        'accent' => [121, 8, 6],
        'text' => [36, 58, 81],
        'muted' => [100, 100, 100],
        'rule' => [220, 203, 175],
        'D' => [47, 109, 181],
        'R' => [176, 48, 40],
        'other' => [120, 120, 120],
        'stopped' => [176, 48, 40],
        'amended' => [143, 100, 0],
        'white' => [255, 255, 255],
    ];

    private const array PARTY_NAMES = ['D' => 'Democrats', 'R' => 'Republicans'];

    /** @var GdImage */
    private $image;

    /** @var array Allocated colors, by name */
    private array $color = [];

    public function __construct(
        /** @var array The post's candidate */
        private array $candidate
    )
    {
    }

    private static function font(bool $bold = false): string
    {
        return __DIR__ . '/fonts/NotoSans-' . ($bold ? 'Bold' : 'Regular') . '.ttf';
    }

    /**
     * The picture, as a PNG.
     */
    public function png(): string
    {
        $this->image = imagecreatetruecolor(self::WIDTH, self::HEIGHT);
        imagealphablending($this->image, true);
        foreach (self::COLORS as $name => [$r, $g, $b]) {
            $this->color[$name] = imagecolorallocate($this->image, $r, $g, $b);
        }
        imagefilledrectangle($this->image, 0, 0, self::WIDTH, self::HEIGHT, $this->color['background']);
        imagefilledrectangle($this->image, 0, 0, self::WIDTH, 12, $this->color['accent']);

        $this->drawBill();
        $this->drawVote();
        $this->drawStages();

        ob_start();
        imagepng($this->image, null, 6);
        imagedestroy($this->image);

        return (string) ob_get_clean();
    }

    /**
     * Text, wrapped to a width, in at most some lines (the last ending in "…" if it doesn't fit).
     *
     * @return int The y of the bottom of the last line
     */
    private function paragraph(string $text, int $x, int $y, int $width, float $size, bool $bold, string $color, int $max_lines, float $leading = 1.3): int
    {
        $lines = $this->wrap($text, $width, $size, $bold, $max_lines);
        $line_height = (int) round($size * $leading * 96 / 72);
        foreach ($lines as $i => $line) {
            imagettftext($this->image, $size, 0, $x, $y + (int) round($size * 96 / 72) + $i * $line_height,
                $this->color[$color], self::font($bold), $line);
        }

        return $y + count($lines) * $line_height;
    }

    /**
     * @return string[]
     */
    private function wrap(string $text, int $width, float $size, bool $bold, int $max_lines): array
    {
        $words = preg_split('/\s+/u', trim($text)) ?: [];
        $lines = [];
        $line = '';
        foreach ($words as $index => $word) {
            $try = $line === '' ? $word : $line . ' ' . $word;
            if ($this->width($try, $size, $bold) <= $width || $line === '') {
                $line = $try;
                continue;
            }
            $lines[] = $line;
            $line = $word;
            if (count($lines) === $max_lines) {
                $line = '';
                // There's more than fits: end the last line with an ellipsis.
                $last = array_pop($lines);
                while ($last !== '' && $this->width($last . '…', $size, $bold) > $width) {
                    $last = preg_replace('/\s*\S+$/u', '', $last);
                }
                $lines[] = rtrim($last, ' ,;:') . '…';
                return $lines;
            }
        }
        if ($line !== '') {
            $lines[] = $line;
        }

        return $lines;
    }

    private function width(string $text, float $size, bool $bold): int
    {
        $box = imagettfbbox($size, 0, self::font($bold), $text);

        return $box[2] - $box[0];
    }

    /**
     * What was done, and what the bill is, at left.
     */
    private function drawBill(): void
    {
        $bill = $this->candidate['bill'];
        $details = $this->candidate['details'] ?? [];
        $x = self::MARGIN;

        $label = mb_strtoupper(BillPosts::number($bill['number']) . ' · ' . $bill['year'] . ' session');
        imagettftext($this->image, 15, 0, $x, 62, $this->color['accent'], self::font(true), $label);
        $site = 'Richmond Sunlight';
        imagettftext($this->image, 15, 0, self::WIDTH - self::MARGIN - $this->width($site, 15, true), 62,
            $this->color['muted'], self::font(true), $site);

        $y = $this->paragraph(BillPosts::headline($this->candidate), $x, 80, self::LEFT_WIDTH, 32, true, 'text', 2, 1.2);
        $catch_line = html_entity_decode((string) $bill['catch_line'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $y = $this->paragraph(rtrim($catch_line, '.'), $x, $y + 14, self::LEFT_WIDTH, 19, true, 'text', 2);
        $summary = (string) ($details['summary'] ?? '');
        if ($summary !== '') {
            $lines = max(1, min(5, (int) floor((440 - $y - 10) / 29)));
            $y = $this->paragraph($summary, $x, $y + 8, self::LEFT_WIDTH, 15, false, 'muted', $lines);
        }

        // The patron.
        $patron = $details['patron'] ?? null;
        if ($patron !== null) {
            $name = $patron['name'];
            $photo = $this->photo((string) $patron['shortname'], 64);
            $px = $x;
            if ($photo !== null) {
                imagecopy($this->image, $photo, $x, 452, 0, 0, 64, 64);
                imagedestroy($photo);
                $px += 80;
            }
            imagettftext($this->image, 13, 0, $px, 476, $this->color['muted'], self::font(), 'Patron');
            imagettftext($this->image, 17, 0, $px, 504, $this->color['text'], self::font(true), $name);
        }
    }

    /**
     * A legislator's photo, cropped to a circle, on the background.
     *
     * @return GdImage|null
     */
    private function photo(string $shortname, int $size)
    {
        $path = ($_SERVER['DOCUMENT_ROOT'] ?? dirname(__DIR__)) . '/images/legislators/large/' . basename($shortname) . '.jpg';
        if ($shortname === '' || !is_readable($path)) {
            return null;
        }
        $source = @imagecreatefromjpeg($path);
        if ($source === false) {
            return null;
        }
        $width = imagesx($source);
        $height = imagesy($source);
        $side = min($width, $height);
        $square = imagecreatetruecolor($size, $size);
        // The top of a portrait, where the face is.
        imagecopyresampled($square, $source, 0, 0, (int) (($width - $side) / 2), 0, $size, $size, $side, $side);
        imagedestroy($source);

        // Paint the corners in the background's color, leaving a circle.
        [$r, $g, $b] = self::COLORS['background'];
        $background = imagecolorallocate($square, $r, $g, $b);
        $radius = $size / 2;
        for ($py = 0; $py < $size; $py++) {
            for ($px = 0; $px < $size; $px++) {
                if (($px + .5 - $radius) ** 2 + ($py + .5 - $radius) ** 2 > $radius ** 2) {
                    imagesetpixel($square, $px, $py, $background);
                }
            }
        }

        return $square;
    }

    /**
     * The tally, and how each party voted, at right; or, for an action without a roll call (as
     * the governor's), how each chamber voted on the bill.
     */
    private function drawVote(): void
    {
        $x = self::RIGHT_X;
        $right = self::WIDTH - self::MARGIN;
        $vote = $this->candidate['action']['vote'] ?? null;
        $details = $this->candidate['details'] ?? [];

        if (is_array($vote) && empty($vote['voice']) && isset($vote['yes'], $vote['no'])) {
            $tally = $vote['yes'] . '–' . $vote['no'];
            imagettftext($this->image, 54, 0, $x, 160, $this->color['text'], self::font(true), $tally);
            imagettftext($this->image, 14, 0, $x, 190, $this->color['muted'], self::font(),
                'yes–no' . (!empty($vote['abstaining']) ? ', ' . $vote['abstaining'] . ' abstaining' : ''));
            if (is_array($details['parties'] ?? null) && $details['parties'] !== []) {
                $y = $this->drawParties($details['parties'], 232, 62);
                imagettftext($this->image, 12, 0, $x, $y - 8, $this->color['muted'], self::font(), 'Solid: yes. Outlined: no.');
            }
            return;
        }

        $y = 104;
        foreach ($details['floor_votes'] ?? [] as $floor) {
            $chamber = ucfirst((string) $floor['chamber']);
            $label = $floor['passed'] ? 'Passed the ' . $chamber : 'Defeated in the ' . $chamber;
            $tally = $floor['vote']['yes'] . '–' . $floor['vote']['no'];
            imagettftext($this->image, 17, 0, $x, $y, $this->color['text'], self::font(true), $label);
            imagettftext($this->image, 17, 0, $right - $this->width($tally, 17, true), $y,
                $this->color['text'], self::font(true), $tally);
            $y = is_array($floor['parties'] ?? null) && $floor['parties'] !== []
                ? $this->drawParties($floor['parties'], $y + 34, 44, 13)
                : $y + 40;
            $y += 24;
        }
        if (($details['floor_votes'] ?? []) !== []) {
            imagettftext($this->image, 12, 0, $x, $y - 20, $this->color['muted'], self::font(), 'Solid: yes. Outlined: no.');
        }
    }

    /**
     * How each party voted: each one's name, its yeas and nays, and a bar of them, solid for yes
     * and outlined for no.
     *
     * @param array $parties By party, then vote ("Y" or "N"): the number of votes
     * @return int The y below the last
     */
    private function drawParties(array $parties, int $y, int $step, float $size = 15): int
    {
        $x = self::RIGHT_X;
        $right = self::WIDTH - self::MARGIN;
        $order = fn($party) => ['D' => 0, 'R' => 1][$party] ?? 9;
        uksort($parties, fn($a, $b) => $order($a) <=> $order($b));
        $most = max(array_map(fn($counts) => ($counts['Y'] ?? 0) + ($counts['N'] ?? 0), $parties)) ?: 1;
        foreach ($parties as $party => $counts) {
            $yes = (int) ($counts['Y'] ?? 0);
            $no = (int) ($counts['N'] ?? 0);
            $color = isset(self::PARTY_NAMES[$party]) ? $party : 'other';
            $name = self::PARTY_NAMES[$party] ?? 'Independents';
            imagettftext($this->image, $size, 0, $x, $y, $this->color['text'], self::font(), $name);
            $count = $yes . '–' . $no;
            imagettftext($this->image, $size, 0, $right - $this->width($count, $size, false), $y,
                $this->color['text'], self::font(), $count);
            $bar = $right - $x;
            $yes_width = (int) round($bar * $yes / $most);
            $no_width = (int) round($bar * $no / $most);
            $top = $y + (int) round($size * .6);
            $height = (int) round($size * .8);
            if ($yes_width > 0) {
                imagefilledrectangle($this->image, $x, $top, $x + $yes_width - 1, $top + $height, $this->color[$color]);
            }
            if ($no_width > 0) {
                imagerectangle($this->image, $x + $yes_width, $top, $x + $yes_width + $no_width - 1, $top + $height, $this->color[$color]);
            }
            $y += $step;
        }

        return $y;
    }

    /**
     * How far the bill has come, along the bottom.
     */
    private function drawStages(): void
    {
        $stages = $this->candidate['details']['stages'] ?? [];
        if ($stages === []) {
            return;
        }
        imageline($this->image, self::MARGIN, 540, self::WIDTH - self::MARGIN, 540, $this->color['rule']);
        $count = count($stages);
        $span = (self::WIDTH - 2 * self::MARGIN - 160) / max(1, $count - 1);
        $y = 572;
        $points = [];
        foreach ($stages as $i => $stage) {
            $points[] = (int) round(self::MARGIN + 80 + $i * $span);
        }
        // The line between stages: solid as far as the bill has come.
        for ($i = 0; $i < $count - 1; $i++) {
            $reached = in_array($stages[$i + 1]['state'], ['done', 'stopped', 'amended'], true);
            imagesetthickness($this->image, $reached ? 4 : 2);
            imageline($this->image, $points[$i], $y, $points[$i + 1], $y, $this->color[$reached ? 'text' : 'rule']);
        }
        imagesetthickness($this->image, 1);
        foreach ($stages as $i => $stage) {
            $cx = $points[$i];
            $state = $stage['state'];
            $color = match ($state) {
                'done' => 'text',
                'stopped' => 'stopped',
                'amended' => 'amended',
                default => 'rule',
            };
            if (!empty($stage['current'])) {
                imagefilledellipse($this->image, $cx, $y, 34, 34, $this->color['background']);
                imageellipse($this->image, $cx, $y, 34, 34, $this->color[$color]);
                imageellipse($this->image, $cx, $y, 33, 33, $this->color[$color]);
            }
            imagefilledellipse($this->image, $cx, $y, 20, 20, $state === null ? $this->color['background'] : $this->color[$color]);
            imageellipse($this->image, $cx, $y, 20, 20, $this->color[$color]);
            if ($state === 'stopped') {
                imagesetthickness($this->image, 2);
                imageline($this->image, $cx - 4, $y - 4, $cx + 4, $y + 4, $this->color['white']);
                imageline($this->image, $cx - 4, $y + 4, $cx + 4, $y - 4, $this->color['white']);
                imagesetthickness($this->image, 1);
            }
            $label = $stage['label'];
            $bold = !empty($stage['current']);
            imagettftext($this->image, 13, 0, $cx - (int) ($this->width($label, 13, $bold) / 2), $y + 40,
                $this->color[$state === null ? 'muted' : 'text'], self::font($bold), $label);
        }
    }
}

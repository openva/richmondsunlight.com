<?php

use PHPUnit\Framework\TestCase;

/**
 * The HTML of the portfolio pages that a portfolio's owner sees (PortfolioView): the forms for
 * creating and editing portfolios, which /portfolios/ shows several of at once (each in a dialog),
 * and the list of a portfolio's bills.
 */
class PortfolioViewTest extends TestCase
{
    /** Test user 90001 (deploy/mysql/test-users.sql). */
    private const USER = 90001;

    /** Portfolios made by a test, deleted afterward. */
    private array $made = [];

    protected function setUp(): void
    {
        $database = new Database();
        if ($database->connect_mysqli() === false) {
            $this->markTestSkipped('No database.');
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->made as $hash) {
            Portfolio::delete($hash, self::USER);
        }
    }

    private function dom(string $html): DOMXPath
    {
        $dom = new DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8"><body>' . $html . '</body>');
        libxml_clear_errors();
        return new DOMXPath($dom);
    }

    private function value(DOMXPath $xpath, string $query): ?string
    {
        $node = $xpath->query($query)->item(0);
        return $node?->nodeValue;
    }

    /**
     * Every label is for something there, and no two elements have the same ID.
     */
    private function assertLabelsAndIdsHold(string $html): void
    {
        $xpath = $this->dom($html);
        $ids = [];
        foreach ($xpath->query('//*[@id]') as $node) {
            $ids[] = $node->getAttribute('id');
        }
        $this->assertSame(array_unique($ids), $ids, 'Duplicate IDs');
        foreach ($xpath->query('//label[@for]') as $label) {
            $this->assertContains($label->getAttribute('for'), $ids, 'A label for nothing: ' . $label->getAttribute('for'));
        }
    }

    public function testCreatingAPortfolio(): void
    {
        $xpath = $this->dom(PortfolioView::form());

        $this->assertSame('/photosynthesis/process-actions.php', $this->value($xpath, '//form/@action'));
        $this->assertSame('y', $this->value($xpath, '//input[@name="add-portfolio"]/@value'));
        $this->assertSame('Create', $this->value($xpath, '//input[@type="submit"]/@value'));
        $this->assertNotNull($this->value($xpath, '//input[@name="csrf_token"]/@value'));
        // Public, without email, unless chosen otherwise.
        $this->assertSame('y', $this->value($xpath, '//input[@name="form_data[public]"][@checked]/@value'));
        $this->assertSame('none', $this->value($xpath, '//input[@name="form_data[notify]"][@checked]/@value'));
        $this->assertSame(0, $xpath->query('//button[contains(@class, "cancel")]')->length);
    }

    public function testEditingAPortfolioShowsWhatsSaved(): void
    {
        $xpath = $this->dom(PortfolioView::form(['id' => 12, 'hash' => 'pwt01', 'name' => 'Water <bills> & "wells"',
            'notes' => '</textarea><script>alert(1)</script>', 'public' => 'n', 'notify' => 'daily']));

        $this->assertSame('/portfolios/edit/pwt01/', $this->value($xpath, '//form/@action'));
        $this->assertSame('12', $this->value($xpath, '//input[@name="form_data[id]"]/@value'));
        $this->assertSame(0, $xpath->query('//input[@name="add-portfolio"]')->length);
        $this->assertSame('Save Changes', $this->value($xpath, '//input[@type="submit"]/@value'));
        $this->assertSame('Water <bills> & "wells"', $this->value($xpath, '//input[@name="form_data[name]"]/@value'));
        $this->assertSame('</textarea><script>alert(1)</script>', $this->value($xpath, '//textarea[@name="form_data[notes]"]'));
        $this->assertSame(0, $xpath->query('//script')->length);
        $this->assertSame('n', $this->value($xpath, '//input[@name="form_data[public]"][@checked]/@value'));
        $this->assertSame('daily', $this->value($xpath, '//input[@name="form_data[notify]"][@checked]/@value'));
    }

    /**
     * In a dialog, the name has the focus, and there's a button to close it without saving.
     */
    public function testAFormInADialog(): void
    {
        $xpath = $this->dom(PortfolioView::form([], 'edit-abc12-', true));

        $this->assertSame(1, $xpath->query('//input[@id="edit-abc12-name"][@autofocus]')->length);
        $this->assertSame('dialog', $this->value($xpath, '//button[contains(@class, "cancel")]/@formmethod'));
        $this->assertSame(1, $xpath->query('//button[contains(@class, "cancel")][@formnovalidate]')->length);
    }

    public function testCreatingASmartPortfolio(): void
    {
        $xpath = $this->dom(PortfolioView::smart_form());

        $this->assertSame('y', $this->value($xpath, '//input[@name="add-smart-portfolio"]/@value'));
        // Three tag boxes, each suggesting tags.
        $this->assertSame(3, $xpath->query('//input[@name="form_data[tags][]"]')->length);
        $this->assertSame('smart-tags-new', $this->value($xpath, '//input[@name="form_data[tags][]"]/@list'));
        $this->assertSame(1, $xpath->query('//datalist[@id="smart-tags-new"]')->length);
        // Any patron, and any committee.
        $this->assertSame('', $this->value($xpath, '//select[@name="form_data[patron_id]"]/option[1]/@value'));
        $this->assertSame(0, $xpath->query('//select/option[@selected]')->length);
        $this->assertGreaterThan(0, $xpath->query('//select[@name="form_data[patron_id]"]/optgroup[@label="House"]/option')->length);
        $this->assertGreaterThan(0, $xpath->query('//select[@name="form_data[committee_id]"]/optgroup[@label="Senate"]/option')->length);
    }

    /**
     * A smart portfolio's form shows its criteria: a box for each tag, and one more (up to the most
     * there can be), and its patron and committee.
     */
    public function testEditingASmartPortfolioShowsItsCriteria(): void
    {
        $patrons = Portfolio::patrons();
        $committees = Portfolio::committees();
        $patron = $patrons['house'][0]['id'];
        $committee = $committees['senate'][0]['id'];

        $xpath = $this->dom(PortfolioView::smart_form(['id' => 7, 'hash' => 'abc12', 'name' => 'Schools',
            'tags' => ['education', 'teachers'], 'patron_id' => $patron, 'committee_id' => $committee]));

        $tags = [];
        foreach ($xpath->query('//input[@name="form_data[tags][]"]/@value') as $value) {
            $tags[] = $value->nodeValue;
        }
        $this->assertSame(['education', 'teachers', ''], $tags);
        $this->assertSame((string) $patron, $this->value($xpath, '//select[@name="form_data[patron_id]"]//option[@selected]/@value'));
        $this->assertSame((string) $committee, $this->value($xpath, '//select[@name="form_data[committee_id]"]//option[@selected]/@value'));
        $this->assertSame('y', $this->value($xpath, '//input[@name="edit-smart-portfolio"]/@value'));
        $this->assertSame('7', $this->value($xpath, '//input[@name="form_data[id]"]/@value'));
        $this->assertSame('smart', $this->value($xpath, '//input[@name="form_data[type]"]/@value'));
        $this->assertStringContainsString('the bills that no longer match will be taken out',
            preg_replace('/\s+/', ' ', $this->value($xpath, '//p[@class="warning"]')));

        $full = $this->dom(PortfolioView::smart_form(['tags' => ['a', 'b', 'c', 'd', 'e']]));
        $this->assertSame(Portfolio::MAX_TAGS, $full->query('//input[@name="form_data[tags][]"]')->length);
    }

    /**
     * A saved patron who's no longer serving, or a committee that no longer exists, is still
     * shown, so that saving the form keeps it.
     */
    public function testAFormerPatronAndCommitteeAreKept(): void
    {
        $former_patron = mysqli_fetch_assoc(mysqli_query($GLOBALS['db'], 'SELECT people.id, people.name FROM people
            WHERE NOT EXISTS (SELECT 1 FROM terms WHERE terms.person_id = people.id AND terms.date_ended IS NULL) LIMIT 1'));
        $former_committee = mysqli_fetch_assoc(mysqli_query($GLOBALS['db'], 'SELECT id, name, chamber FROM committees
            WHERE date_ended IS NOT NULL AND parent_id IS NULL LIMIT 1'));
        if (!$former_patron || !$former_committee) {
            $this->markTestSkipped('No former legislator and committee.');
        }

        $xpath = $this->dom(PortfolioView::smart_form(['patron_id' => $former_patron['id'], 'committee_id' => $former_committee['id']]));

        $this->assertSame(
            $former_patron['name'] . ' (no longer serving)',
            $this->value($xpath, '//select[@name="form_data[patron_id]"]/optgroup[@label="Saved"]/option[@selected]')
        );
        $this->assertSame(
            ucfirst($former_committee['chamber']) . ' ' . $former_committee['name'] . ' (no longer exists)',
            $this->value($xpath, '//select[@name="form_data[committee_id]"]/optgroup[@label="Saved"]/option[@selected]')
        );
    }

    /**
     * /portfolios/ has the forms for creating each type, and each portfolio's dialog, at once.
     */
    public function testAPageOfFormsHasNoDuplicateIds(): void
    {
        $html = PortfolioView::form([], 'normal-') . PortfolioView::smart_form([], 'smart-')
            . PortfolioView::create_dialog()
            . PortfolioView::edit_dialog(['id' => 1, 'hash' => 'abc12', 'name' => 'Water', 'notes' => '', 'type' => 'normal',
                'public' => 'y', 'notify' => 'none'])
            . PortfolioView::edit_dialog(['id' => 2, 'hash' => 'xyz34', 'name' => 'Schools', 'notes' => '', 'type' => 'smart',
                'public' => 'y', 'notify' => 'none', 'criteria' => ['tags' => ['education']]]);

        $this->assertLabelsAndIdsHold($html);
    }

    /**
     * A portfolio's dialog has its form, showing what's saved, including a smart portfolio's
     * criteria.
     */
    public function testAPortfoliosDialog(): void
    {
        $xpath = $this->dom(PortfolioView::edit_dialog(['id' => 2, 'hash' => 'xyz34', 'name' => 'Schools & <Kids>', 'notes' => '',
            'type' => 'smart', 'public' => 'n', 'notify' => 'daily', 'criteria' => ['tags' => ['education']]]));

        $this->assertSame('edit-xyz34-title', $this->value($xpath, '//dialog[@id="edit-xyz34"]/@aria-labelledby'));
        $this->assertSame('Edit Schools & <Kids>', $this->value($xpath, '//h2[@id="edit-xyz34-title"]'));
        $this->assertSame('/portfolios/edit/xyz34/', $this->value($xpath, '//dialog//form[@method="post"]/@action'));
        $this->assertSame('education', $this->value($xpath, '//input[@id="edit-xyz34-tag-1"]/@value'));
        $this->assertSame('n', $this->value($xpath, '//input[@name="form_data[public]"][@checked]/@value'));
        $this->assertSame('dialog', $this->value($xpath, '//header/form/@method'));
    }

    /**
     * The dialog for creating a portfolio has both forms, each in a tab, each with a button that
     * closes the dialog; the button that opens it goes to a page with them, without JavaScript.
     */
    public function testTheCreateDialog(): void
    {
        $xpath = $this->dom(PortfolioView::create_dialog());

        $this->assertSame('create-portfolio-title', $this->value($xpath, '//dialog[@id="create-portfolio"]/@aria-labelledby'));
        $this->assertSame('Create a Portfolio', $this->value($xpath, '//h2[@id="create-portfolio-title"]'));
        $this->assertSame('y', $this->value($xpath, '//div[@id="create-normal-portfolio"]//input[@name="add-portfolio"]/@value'));
        $this->assertSame('y', $this->value($xpath, '//div[@id="create-smart-portfolio"]//input[@name="add-smart-portfolio"]/@value'));
        $this->assertSame(2, $xpath->query('//form[@method="post"][@action="/photosynthesis/process-actions.php"]')->length);
        $this->assertSame(2, $xpath->query('//button[@formmethod="dialog"]')->length);

        $link = $this->dom(PortfolioView::create_link());
        $this->assertSame('/portfolios/create/', $this->value($link, '//a/@href'));
        $this->assertSame('create-portfolio', $this->value($link, '//a/@data-dialog'));

        // On its own page, there's no dialog to close.
        $this->assertSame(0, $this->dom(PortfolioView::create_forms())->query('//button[@formmethod="dialog"]')->length);
    }

    public function testThePortfolioScriptForAPublicPortfolio(): void
    {
        $xpath = $this->dom(PortfolioView::embed(['hash' => 'abc12', 'public' => 'y']));

        $this->assertSame('<script src="' . SITE_BASE_URL . '/js/portfolio-abc12.js"></script>', $this->value($xpath, '//textarea[@id="embed-abc12"]'));
        $this->assertSame('embed-abc12', $this->value($xpath, '//button[@class="copy"]/@data-for'));
    }

    /**
     * A private portfolio can't be shown on another site, so it says how to make it public.
     */
    public function testAPrivatePortfolioIsntOffered(): void
    {
        $xpath = $this->dom(PortfolioView::embed(['hash' => 'abc12', 'public' => 'n']));

        $this->assertSame(0, $xpath->query('//textarea')->length);
        $this->assertSame('edit-abc12', $this->value($xpath, '//a[text()="make it public"]/@data-dialog'));
    }

    /**
     * A portfolio's bills, most recently acted on first (across months and years: by the date,
     * not by how it's written, "12/14/24").
     */
    public function testBillsAreListedMostRecentlyActedOnFirst(): void
    {
        $portfolio = Portfolio::create(self::USER, ['name' => 'View test']);
        $this->assertNotNull($portfolio);
        $this->made[] = $portfolio['hash'];
        // Last acted on 11/18/24, 12/14/24, 3/24/25, and 4/2/25.
        foreach (['HB41', 'HB1561', 'SB1350', 'HB2723'] as $number) {
            $this->assertNotNull(Portfolio::add_bill($portfolio['hash'], self::USER, $number), $number);
        }

        $xpath = $this->dom(PortfolioView::bills($portfolio, self::USER));

        $numbers = [];
        foreach ($xpath->query('//table[@id="listing-' . $portfolio['hash'] . '"]/tbody/tr[not(@class="notes")]/td[1]/a') as $link) {
            $numbers[] = $link->nodeValue;
        }
        $this->assertSame(['HB2723', 'SB1350', 'HB1561', 'HB41'], $numbers);
    }

    /**
     * Each bill has a button to remove it, and its notes in a row of their own, hidden until there
     * are some.
     */
    public function testABillsButtonsAndNotes(): void
    {
        $portfolio = Portfolio::create(self::USER, ['name' => 'View test']);
        $this->made[] = $portfolio['hash'];
        Portfolio::add_bill($portfolio['hash'], self::USER, 'HB41');

        $xpath = $this->dom(PortfolioView::bills($portfolio, self::USER));

        $record = $this->value($xpath, '//form[@class="delete-bill"]/input[@name="delete-bill"]/@value');
        $this->assertMatchesRegularExpression('/^' . $portfolio['hash'] . '-\d+$/', $record);
        $this->assertSame('/portfolios/notes/' . $record . '/', $this->value($xpath, '//a[@class="note-button"]/@href'));
        $this->assertSame('Add a note', $this->value($xpath, '//a[@class="note-button"]'));
        $this->assertSame(1, $xpath->query('//tr[@class="notes"][@hidden]')->length);
    }

    public function testAPortfolioWithoutBills(): void
    {
        $portfolio = Portfolio::create(self::USER, ['name' => 'View test']);
        $this->made[] = $portfolio['hash'];

        $xpath = $this->dom(PortfolioView::bills($portfolio, self::USER));

        $this->assertStringContainsString('Add some bills to your portfolio', $this->value($xpath, '//div[@class="no-bills"]'));
        $this->assertSame(0, $xpath->query('//table')->length);
    }
}

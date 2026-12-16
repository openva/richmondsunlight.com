<?php

use PHPUnit\Framework\TestCase;

// Test doubles (PHP doesn't support inner classes, so these live at file scope)

class TestLog extends Log
{
    public function __construct()
    {
        // Skip parent constructor to avoid external dependencies.
    }

    public function put($message, $level = 3)
    {
        // No-op for tests.
    }
}

class ImportTestDouble extends Import
{
    public array $requests = [];
    public array $httpDownloads = [];

    public function __construct(private array $mockResponses, private array $mockHttpDownloads = [])
    {
        parent::__construct(new TestLog());
    }

    protected function lis_api_request($path, array $query = [])
    {
        $this->requests[] = ['path' => $path, 'query' => $query];
        return $this->mockResponses[$path] ?? [];
    }

    protected function performHttpDownload(string $url)
    {
        $this->httpDownloads[] = $url;
        return $this->mockHttpDownloads[$url] ?? false;
    }
}

class GetBillTextApiTest extends TestCase
{
    private function createImport(): ImportTestDouble
    {
        $mockResponse = [
            '/LegislationText/api/getlegislationtextbyidasync' => [
                'ListItems' => [
                    [
                        'DraftText' => '<p>Current version text</p>',
                        'TextFormat' => 'HTML',
                        'TextFormatID' => 2,
                        'DocumentCode' => 'HB1H1',
                        'VersionDate' => '2024-02-01T12:00:00',
                        'LegislationTextID' => 200,
                    ],
                    [
                        'DraftText' => '<p>Older version text</p>',
                        'TextFormat' => 'HTML',
                        'TextFormatID' => 2,
                        'DocumentCode' => 'HB1',
                        'VersionDate' => '2024-01-01T12:00:00',
                        'LegislationTextID' => 100,
                    ],
                    [
                        'DraftText' => null,
                        'TextFormat' => 'PDF',
                        'TextFormatID' => 1,
                        'DocumentCode' => 'HB1H1',
                        'VersionDate' => '2024-02-01T12:30:00',
                        'LegislationTextID' => 201,
                        'PDFFile' => [
                            ['FileURL' => 'https://example.com/mock.pdf'],
                        ],
                    ],
                ],
            ],
        ];

        $mockHttpDownloads = [
            'https://example.com/mock.pdf' => [
                'body' => "%PDF-FAKE\n%%EOF",
                'content_type' => 'application/pdf',
                'status' => 200,
            ],
        ];

        $import = new ImportTestDouble($mockResponse, $mockHttpDownloads);
        $import->bill_number = 'HB1';
        $import->document_number = 'HB1H1';
        return $import;
    }

    // --- get_bill_text_api() ---

    public function testGetBillTextApiStoresDraftText(): void
    {
        $import = $this->createImport();
        $import->get_bill_text_api();
        $this->assertSame('<p>Current version text</p>', $import->text, 'Expected DraftText not stored on Import::$text');
    }

    public function testGetBillTextApiPreservesDocumentCode(): void
    {
        $import = $this->createImport();
        $import->get_bill_text_api();
        $this->assertSame('HB1H1', $import->document_number, 'Document code was not preserved after API call');
    }

    public function testGetBillTextApiPassesLegislationNumber(): void
    {
        $import = $this->createImport();
        $import->get_bill_text_api();
        $this->assertSame('HB1', $import->requests[0]['query']['legislationNumber'] ?? null, 'legislationNumber not passed to API');
    }

    public function testGetBillTextApiInvokesLisApiRequest(): void
    {
        $import = $this->createImport();
        $import->get_bill_text_api();
        $this->assertNotEmpty($import->requests, 'Expected lis_api_request to be invoked');
    }

    // --- get_bill_pdf_api() ---

    public function testGetBillPdfApiReturnsPdfData(): void
    {
        $import = $this->createImport();
        $import->get_bill_text_api();
        $this->assertSame("%PDF-FAKE\n%%EOF", $import->get_bill_pdf_api(), 'PDF data not returned from get_bill_pdf_api');
    }


    public function testGetBillPdfApiCachesPdf(): void
    {
        $import = $this->createImport();
        $import->get_bill_text_api();
        $import->get_bill_pdf_api();
        $this->assertSame("%PDF-FAKE\n%%EOF", $import->pdf, 'PDF content was not cached in Import::$pdf');
    }

    public function testGetBillPdfApiDownloadsThePdfFile(): void
    {
        $import = $this->createImport();
        $import->get_bill_text_api();
        $import->get_bill_pdf_api();
        $this->assertSame(['https://example.com/mock.pdf'], $import->httpDownloads, 'Expected the version\'s PDF FileURL to be downloaded');
    }

    /**
     * A bill's versions as LIS lists them, newest first: here, a committee's amendment, which has
     * no PDF, and the introduced text, which does. The PDF's format is given only in PDFFile.
     */
    private function createImportWithAmendment(array $introducedPdfFile, array $downloads = []): ImportTestDouble
    {
        $import = new ImportTestDouble([
            '/LegislationText/api/getlegislationtextbyidasync' => [
                'TextsList' => [
                    [
                        'LegislationTextID' => 261505,
                        'LegislationNumber' => 'SB259',
                        'DocumentCode' => 'SB259AS1',
                        'Description' => 'Education and Health Amendment',
                        'VersionDate' => '2026-01-30T14:48:00',
                        'PDFFile' => null,
                    ],
                    [
                        'LegislationTextID' => 259144,
                        'LegislationNumber' => 'SB259',
                        'DocumentCode' => 'SB259     ', // padded, as LIS pads older sessions' codes
                        'Description' => 'Introduced',
                        'VersionDate' => '2026-01-12T15:41:00',
                        'PDFFile' => $introducedPdfFile,
                    ],
                ],
            ],
        ], $downloads);
        $import->bill_number = 'SB259';
        $import->document_number = null;
        return $import;
    }

    public function testGetBillPdfApiPassesOverNewerVersionsWithoutPdfs(): void
    {
        $url = 'https://lis.blob.core.windows.net/files/1229757.PDF';
        $import = $this->createImportWithAmendment(
            [['TextFormatID' => 1, 'TextFormat' => 'PDF', 'FileURL' => $url]],
            [$url => ['body' => "%PDF-FAKE\n%%EOF", 'content_type' => 'application/pdf', 'status' => 200]]
        );
        $this->assertSame("%PDF-FAKE\n%%EOF", $import->get_bill_pdf_api());
        $this->assertSame([$url], $import->httpDownloads);
        $this->assertSame('SB259', $import->document_number);
    }

    public function testGetBillPdfApiReturnsNullWhenNoVersionHasAPdf(): void
    {
        $import = $this->createImportWithAmendment([]);
        $this->assertNull($import->get_bill_pdf_api());
        $this->assertSame([], $import->httpDownloads);
    }

    public function testGetBillPdfApiAsksForAllVersionsWhenOneIsNamed(): void
    {
        $import = $this->createImport();
        $import->get_bill_pdf_api();
        $query = $import->requests[0]['query'];
        $this->assertArrayNotHasKey('IsActive', $query, 'IsActive hides superseded versions');
        $this->assertArrayNotHasKey('documentNumber', $query, 'LIS\'s filter misses padded codes');
    }

    public function testGetBillPdfApiFindsANamedVersionWhoseCodeIsPadded(): void
    {
        $url = 'https://lis.blob.core.windows.net/files/1229757.PDF';
        $import = $this->createImportWithAmendment(
            [['TextFormatID' => 1, 'TextFormat' => 'PDF', 'FileURL' => $url]],
            [$url => ['body' => "%PDF-FAKE\n%%EOF", 'content_type' => 'application/pdf', 'status' => 200]]
        );
        $import->document_number = 'SB259';
        $this->assertSame("%PDF-FAKE\n%%EOF", $import->get_bill_pdf_api());
        $this->assertSame('SB259', $import->document_number);
    }

    public function testGetBillPdfApiAsksForActiveVersionsWhenNoneIsNamed(): void
    {
        $import = $this->createImportWithAmendment([]);
        $import->get_bill_pdf_api();
        $this->assertSame('true', $import->requests[0]['query']['IsActive'] ?? null);
        $this->assertArrayNotHasKey('documentNumber', $import->requests[0]['query']);
    }

    public function testGetBillPdfApiReturnsNullWhenTheNamedVersionHasNoPdf(): void
    {
        $url = 'https://lis.blob.core.windows.net/files/1229757.PDF';
        $import = $this->createImportWithAmendment(
            [['TextFormatID' => 1, 'TextFormat' => 'PDF', 'FileURL' => $url]],
            [$url => ['body' => "%PDF-FAKE\n%%EOF", 'content_type' => 'application/pdf', 'status' => 200]]
        );
        $import->document_number = 'sb259as1';
        $this->assertNull($import->get_bill_pdf_api(), 'another version\'s PDF must not stand in for it');
        $this->assertSame([], $import->httpDownloads);
    }

    public function testGetBillPdfApiGetsTheNamedVersion(): void
    {
        $url = 'https://lis.blob.core.windows.net/files/1229757.PDF';
        $import = $this->createImportWithAmendment(
            [['TextFormatID' => 1, 'TextFormat' => 'PDF', 'FileURL' => $url]],
            [$url => ['body' => "%PDF-FAKE\n%%EOF", 'content_type' => 'application/pdf', 'status' => 200]]
        );
        $import->document_number = 'SB259';
        $this->assertSame("%PDF-FAKE\n%%EOF", $import->get_bill_pdf_api());
    }

    public function testGetBillPdfApiReturnsNullWhenLisDoesntListTheNamedVersion(): void
    {
        $import = $this->createImportWithAmendment([]);
        $import->document_number = 'SB259ER';
        $this->assertNull($import->get_bill_pdf_api());
        $this->assertSame(1, count($import->requests), 'no retry for some other version');
    }

    public function testGetBillPdfApiFailsWhenLisListsNoVersions(): void
    {
        $import = new ImportTestDouble([]);
        $import->bill_number = 'SB259';
        $import->document_number = 'SB259';
        $this->assertFalse($import->get_bill_pdf_api());
    }

    public function testGetBillPdfApiFailsWhenThePdfFileIsntAPdf(): void
    {
        $url = 'https://lis.blob.core.windows.net/files/1229757.PDF';
        $import = $this->createImportWithAmendment(
            [['TextFormatID' => 1, 'TextFormat' => 'PDF', 'FileURL' => $url]],
            [$url => ['body' => '<html>Not found</html>', 'content_type' => 'text/html', 'status' => 200]]
        );
        $this->assertFalse($import->get_bill_pdf_api());
    }

    // --- get_bill_pdf_api() with destination path ---

    public function testGetBillPdfApiWithDestinationPathReturnsPath(): void
    {
        $import = $this->createImport();
        $import->get_bill_text_api();
        $tempFile = tempnam(sys_get_temp_dir(), 'bill-pdf-');
        try {
            $resultPath = $import->get_bill_pdf_api($tempFile);
            $this->assertSame($tempFile, $resultPath, 'Destination path not returned when saving PDF');
        } finally {
            if (file_exists($tempFile)) {
                unlink($tempFile);
            }
        }
    }

    public function testGetBillPdfApiWithDestinationPathSavesFile(): void
    {
        $import = $this->createImport();
        $import->get_bill_text_api();
        $tempFile = tempnam(sys_get_temp_dir(), 'bill-pdf-');
        try {
            $import->get_bill_pdf_api($tempFile);
            $this->assertFileExists($tempFile);
            $this->assertSame("%PDF-FAKE\n%%EOF", file_get_contents($tempFile), 'PDF file was not written as expected');
        } finally {
            if (file_exists($tempFile)) {
                unlink($tempFile);
            }
        }
    }
}

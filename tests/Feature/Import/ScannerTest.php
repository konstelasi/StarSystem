<?php

namespace Tests\Feature\Import;

use App\Import\WordPress\Scanner;
use App\Import\WordPress\WxrException;
use App\Models\WordPressImport;
use App\Models\WordPressImportRow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CrossSite;
use Tests\TestCase;

class ScannerTest extends TestCase
{
    use CrossSite, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->asSite($this->defaultSite());
    }

    private function import(string $path): WordPressImport
    {
        return WordPressImport::create([
            'status' => WordPressImport::SCANNING,
            'file_name' => basename($path),
            'path' => $path,
        ]);
    }

    public function test_it_counts_the_export_and_keeps_posts_and_files()
    {
        $import = $this->import(base_path('tests/Fixtures/wordpress-export.xml'));

        app(Scanner::class)->scan($import, microtime(true) + 30);

        $this->assertSame(WordPressImport::READY, $import->status);
        $this->assertSame('old.example.com', $import->source);
        $this->assertEquals(['post' => 3, 'page' => 3], $import->summary['types']);
        $this->assertSame(['news' => 'News'], $import->summary['categories']);
        $this->assertSame(1, $import->summary['media']);
        $this->assertSame(['old.example.com'], $import->summary['hosts']);
        $this->assertSame([10, 11, 13, 15, 16, 17, 20], WordPressImportRow::query()->orderBy('position')->pluck('wp_id')->all());

        $first = WordPressImportRow::query()->where('wp_id', 10)->firstOrFail();
        $this->assertSame('Rina Wati', $first->payload['author']);
        $this->assertSame('2024-01-02 10:00:00', $first->payload['date']);
        $this->assertSame(20, $first->payload['thumbnail']);
        $this->assertSame('https://old.example.com/about/team/', WordPressImportRow::query()->where('wp_id', 16)->firstOrFail()->payload['link']);

        // With no GMT date the local one is used.
        $this->assertSame('2024-02-01 09:00:00', WordPressImportRow::query()->where('wp_id', 11)->firstOrFail()->payload['date']);
    }

    public function test_a_scan_cut_short_goes_on_from_where_it_stopped()
    {
        $import = $this->import(base_path('tests/Fixtures/wordpress-export.xml'));
        $requests = 0;

        // A deadline in the past reads one element per request.
        while ($import->status === WordPressImport::SCANNING && $requests < 100) {
            app(Scanner::class)->scan($import->refresh(), 0);
            $requests++;
        }

        $this->assertSame(WordPressImport::READY, $import->status);
        $this->assertGreaterThan(5, $requests);
        $this->assertSame(7, WordPressImportRow::query()->count());
        $this->assertSame(1, $import->summary['media']);
        $this->assertEquals(['post' => 3, 'page' => 3], $import->summary['types']);
    }

    public function test_a_document_type_is_refused_before_any_entity_is_read()
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'ss-wxr-');
        file_put_contents($path, '<?xml version="1.0"?><!DOCTYPE rss [<!ENTITY x SYSTEM "file:///etc/passwd">]><rss><channel><title>&x;</title></channel></rss>');

        $this->expectException(WxrException::class);
        $this->expectExceptionMessage('document type');

        app(Scanner::class)->scan($this->import($path), microtime(true) + 30);
    }

    public function test_a_cut_off_file_and_another_kind_of_file_are_refused()
    {
        $whole = (string) file_get_contents(base_path('tests/Fixtures/wordpress-export.xml'));

        foreach ([substr($whole, 0, 1500), '<html><body>Hello</body></html>'] as $contents) {
            $path = (string) tempnam(sys_get_temp_dir(), 'ss-wxr-');
            file_put_contents($path, $contents);

            try {
                app(Scanner::class)->scan($this->import($path), microtime(true) + 30);
                $this->fail('The file was accepted.');
            } catch (WxrException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }
}

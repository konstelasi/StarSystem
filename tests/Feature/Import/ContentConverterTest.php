<?php

namespace Tests\Feature\Import;

use App\Import\WordPress\ContentConverter;
use Tests\TestCase;

class ContentConverterTest extends TestCase
{
    public function test_classic_content_gets_paragraphs_and_loses_scripts()
    {
        $result = app(ContentConverter::class)->convert("First\nsecond\n\nThird<script>alert(1)</script>\n\n<pre>a\n\nb</pre>", fn () => null);

        $this->assertStringContainsString('<p>First<br />', $result['html']);
        $this->assertStringContainsString('<p>Third</p>', $result['html']);
        $this->assertStringContainsString("<pre>a\n\nb</pre>", $result['html']);
        $this->assertStringNotContainsString('alert', $result['html']);
        $this->assertContains('Scripts, styles or forms were removed.', $result['notes']);
    }

    public function test_captions_become_figures_and_other_shortcodes_stay_and_are_listed()
    {
        $result = app(ContentConverter::class)->convert(
            '[caption id="a"]<img src="https://old.example.com/a.png?w=1" alt="A"> Text[/caption]'."\n\n".'[gallery ids="1,2"]',
            fn (string $url) => str_contains($url, '/a.png') ? '/files/abc/a.png' : null,
            'old.example.com',
        );

        $this->assertStringContainsString('<figure><img src="/files/abc/a.png"', $result['html']);
        $this->assertStringContainsString('<figcaption>Text</figcaption>', $result['html']);
        $this->assertStringContainsString('[gallery ids', $result['html']);
        $this->assertSame(['Shortcodes kept as text: gallery.'], $result['notes']);
    }

    public function test_block_editor_content_is_left_in_its_own_paragraphs_and_old_images_are_reported()
    {
        $result = app(ContentConverter::class)->convert(
            "<!-- wp:paragraph -->\n<p>About</p>\n<!-- /wp:paragraph -->\n\n<img src=\"https://old.example.com/b.png\">",
            fn () => null,
            'old.example.com',
        );

        $this->assertStringNotContainsString('<p><img', $result['html']);
        $this->assertStringNotContainsString('wp:paragraph', $result['html']);
        $this->assertContains('Some images still point to the old site.', $result['notes']);
    }
}

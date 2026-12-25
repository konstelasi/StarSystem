<?php

namespace Tests\Feature\Website;

use App\Entries\HtmlCleaner;
use App\Models\Site;
use App\Sites\CurrentSite;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Modules\Frontend\HtmlToMarkdown;
use Modules\Frontend\Markdown;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\WithWebsiteModule;
use Tests\TestCase;

class HtmlToMarkdownTest extends TestCase
{
    use RefreshDatabase, WithWebsiteModule;

    protected function setUp(): void
    {
        parent::setUp();

        $this->loadWebsiteModule();
        app(CurrentSite::class)->set(Site::create(['name' => 'Toko', 'domains' => ['toko.test']]));
        $this->app->instance('request', Request::create('http://toko.test/'));
    }

    #[TestWith(['<h1>One</h1><p>Two <strong>three </strong><em>four</em><br>five</p><hr>', "## One\n\nTwo **three** *four*  \nfive\n\n---"])]
    #[TestWith(['<ul><li><p>One</p><ol start="3"><li>Two</li><li>Three</li></ol></li><li>Four</li></ul>', "- One\n  3. Two\n  4. Three\n- Four"])]
    #[TestWith(['<blockquote><p>One</p><p>Two</p></blockquote>', "> One\n>\n> Two"])]
    #[TestWith(['<pre><code>if (a &lt; b) {'."\n".'  `x`'."\n".'}</code></pre><p>Use <code>a`b</code></p>', "```\nif (a < b) {\n  `x`\n}\n```\n\nUse ``a`b``"])]
    #[TestWith(['<table><tr><th>A</th><th>B|C</th></tr><tr><td>1</td><td><p>2</p><p>3</p></td></tr></table>', "| A | B\\|C |\n| --- | --- |\n| 1 | 2 3 |"])]
    #[TestWith(['<p><a href="/about (us)">Us</a> <a href="#top">top</a> <img src="/files/a.png" alt="A [cat]"></p>', '[Us](http://toko.test/about%20%28us%29) top ![A \\[cat\\]](http://toko.test/files/a.png)'])]
    #[TestWith(['<p>10<sup>2</sup> é 面 snake_case</p>', '10<sup>2</sup> é 面 snake_case'])]
    public function test_rich_text_keeps_its_meaning(string $html, string $expected): void
    {
        $this->assertSame($expected, $this->convert($html));
    }

    #[TestWith(['<p># Not a heading</p>', '\\# Not a heading'])]
    #[TestWith(['<p>1. Not a list</p>', '1\\. Not a list'])]
    #[TestWith(['<p>a<br>- b</p>', "a  \n\\- b"])]
    #[TestWith(['<p>*a* [x](javascript:y) &lt;script&gt; &amp;lt; _z_</p>', '\\*a\\* \\[x\\](javascript:y) \\<script> \\&lt; \\_z\\_'])]
    #[TestWith(['<p><a href="javascript:alert(1)">x</a><script>alert(2)</script></p>', 'x'])]
    public function test_what_a_person_typed_is_read_as_text(string $html, string $expected): void
    {
        $this->assertSame($expected, $this->convert($html));
    }

    public function test_plain_text_keeps_its_lines_and_formats_nothing(): void
    {
        $this->assertSame("One  \n\\- two\n\nThree", Markdown::paragraphs("One\r\n- two\r\n\r\nThree"));
        $this->assertSame('\\---', Markdown::text('---'));
        $this->assertSame("````php\n```\n````", Markdown::codeBlock('```', 'php'));
    }

    private function convert(string $html): string
    {
        return app(HtmlToMarkdown::class)->convert((new HtmlCleaner)->clean($html));
    }
}

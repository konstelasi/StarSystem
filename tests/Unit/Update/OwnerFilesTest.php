<?php

namespace Tests\Unit\Update;

use App\Update\Files;
use App\Update\OwnerFiles;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class OwnerFilesTest extends TestCase
{
    private string $base;

    protected function setUp(): void
    {
        parent::setUp();

        $this->base = sys_get_temp_dir().'/starsystem-owner-'.bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        Files::remove($this->base);

        parent::tearDown();
    }

    /**
     * @param  string|null  $live  What is installed, or null when nothing is.
     * @param  string|null  $shipped  What the installed release shipped, or null when it isn't recorded.
     */
    #[TestWith(['app/App.php', 'edited', 'old', 'new', 'replace'])]
    #[TestWith(['public/robots.txt', null, 'old', 'new', 'skip'])]
    #[TestWith(['public/robots.txt', null, null, 'new', 'replace'])]
    #[TestWith(['public/robots.txt', 'new', 'old', 'new', 'replace'])]
    #[TestWith(['public/robots.txt', 'old', 'old', 'new', 'replace'])]
    #[TestWith(['public/robots.txt', 'edited', 'new', 'new', 'skip'])]
    #[TestWith(['public/robots.txt', 'edited', 'old', 'new', 'keep'])]
    #[TestWith(['public/robots.txt', 'edited', null, 'new', 'keep'])]
    public function test_only_what_the_owner_changed_is_left(string $unit, ?string $live, ?string $shipped, string $new, string $expected): void
    {
        $this->write("staging/{$unit}", $new);
        $manifest = null;

        if ($shipped !== null) {
            $this->write('before', $shipped);
            $manifest = [$unit => OwnerFiles::fingerprint("{$this->base}/before")];
        }

        if ($live !== null) {
            $this->write("root/{$unit}", $live);
        }

        $this->assertSame($expected, OwnerFiles::decide($unit, "{$this->base}/root", "{$this->base}/staging", $manifest));
    }

    private const HANDLER = "# php -- BEGIN cPanel-generated handler, do not edit\nAddHandler application/x-httpd-ea-php83 .php\n# php -- END cPanel-generated handler, do not edit";

    public function test_the_hosts_block_is_not_the_owners_change(): void
    {
        $this->write('staging/.htaccess', "new rules\n");
        $this->write('before/.htaccess', "old rules\n");
        $this->write('root/.htaccess', "old rules\r\n\r\n".self::HANDLER."\r\n");
        $shipped = ['.htaccess' => OwnerFiles::fingerprint("{$this->base}/before/.htaccess")];

        $this->assertSame('replace', OwnerFiles::decide('.htaccess', "{$this->base}/root", "{$this->base}/staging", $shipped));

        $this->write('root/.htaccess', "old rules\n# php -- BEGIN with no end\n");

        $this->assertSame('keep', OwnerFiles::decide('.htaccess', "{$this->base}/root", "{$this->base}/staging", $shipped));
    }

    public function test_the_hosts_blocks_go_around_the_new_file_once(): void
    {
        $this->write('live', self::HANDLER."\n\nold rules\n\n# BEGIN other\nx\n# END other\n");
        $this->write('staged', "new rules\n");

        OwnerFiles::carryHostBlocks("{$this->base}/live", "{$this->base}/staged");
        OwnerFiles::carryHostBlocks("{$this->base}/live", "{$this->base}/staged");

        $this->assertSame(self::HANDLER."\n\nnew rules\n\n# BEGIN other\nx\n# END other\n", file_get_contents("{$this->base}/staged"));
    }

    public function test_a_folder_changes_when_any_file_in_it_does(): void
    {
        $this->write('theme/theme.json', '{}');
        $this->write('theme/views/home.blade.php', 'old');
        $before = OwnerFiles::fingerprint("{$this->base}/theme");

        $this->write('theme/views/home.blade.php', 'new');

        $this->assertNotSame($before, OwnerFiles::fingerprint("{$this->base}/theme"));
    }

    public function test_the_manifest_lists_what_an_owner_may_edit(): void
    {
        foreach (['.htaccess', 'app/App.php', 'modules/blog/module.json', 'public/index.php', 'public/build/app.js', 'public/robots.txt', 'themes/default/theme.json'] as $file) {
            $this->write("release/{$file}", 'x');
        }

        $this->assertSame(['.htaccess', 'public/robots.txt', 'themes/default'], array_keys(OwnerFiles::manifest("{$this->base}/release")));
    }

    private function write(string $relative, string $content): void
    {
        $path = "{$this->base}/{$relative}";

        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0775, true);
        }

        file_put_contents($path, $content);
    }
}

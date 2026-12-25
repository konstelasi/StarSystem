<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * The deny rules of the root .htaccess, read as patterns. Apache itself has
 * to be tried on a host.
 */
class RootHtaccessTest extends TestCase
{
    #[TestWith(['.env', true])]
    #[TestWith(['.git/config', true])]
    #[TestWith(['public/.env', true])]
    #[TestWith(['.well-known-x/a', true])]
    #[TestWith(['storage/logs/laravel.log', true])]
    #[TestWith(['docs/modules.md', true])]
    #[TestWith(['.well-known/acme-challenge/abc', false])]
    #[TestWith(['.well-known/security.txt', false])]
    #[TestWith(['INSTALL.txt', true])]
    public function test_private_paths_are_refused(string $path, bool $refused): void
    {
        preg_match_all('/^\s*RewriteRule (\S+) - \[F,L\]/m', (string) file_get_contents(dirname(__DIR__, 2).'/.htaccess'), $rules);

        $matching = array_filter($rules[1], fn (string $pattern) => preg_match('~'.$pattern.'~', $path) === 1);

        $this->assertSame($refused, $matching !== []);
    }

    /**
     * Holds where the root file's rules don't, such as without mod_rewrite.
     */
    public function test_storage_refuses_everything_by_itself(): void
    {
        $this->assertStringContainsString('Require all denied', (string) file_get_contents(dirname(__DIR__, 2).'/storage/.htaccess'));
    }
}

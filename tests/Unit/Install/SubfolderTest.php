<?php

namespace Tests\Unit\Install;

use App\Install\Subfolder;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class SubfolderTest extends TestCase
{
    #[TestWith(['', null])]
    #[TestWith(['/index.php', null])]
    #[TestWith(['/public/index.php', null])]
    #[TestWith(['/starsystem/index.php', 'starsystem'])]
    #[TestWith(['/starsystem/public/index.php', 'starsystem'])]
    #[TestWith(['/a/b/public/index.php', 'a/b'])]
    #[TestWith(['/~name/index.php', '~name'])]
    #[TestWith(['\\starsystem\\public\\index.php', 'starsystem'])]
    public function test_it_names_the_folder_below_the_web_root(string $script, ?string $folder): void
    {
        $this->assertSame($folder, Subfolder::of(new Request(server: ['SCRIPT_NAME' => $script])));
    }
}

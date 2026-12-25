<?php

namespace Tests\Unit;

use App\Sites\SiteLanguage;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class SiteLanguageTest extends TestCase
{
    public function test_dates_can_be_written_in_every_listed_language(): void
    {
        $may = CarbonImmutable::parse('2026-03-15');

        foreach (array_keys(SiteLanguage::NAMES) as $code) {
            $written = $may->settings(['locale' => $code])->translatedFormat('F');

            $this->assertSame($code === 'en', $written === 'March', "{$code} writes {$written}");
        }
    }

    public function test_a_code_outside_the_list_is_kept(): void
    {
        $this->assertContains(['code' => 'su', 'name' => 'su'], SiteLanguage::options('su'));
        $this->assertCount(count(SiteLanguage::NAMES), SiteLanguage::options('id'));
    }
}

<?php

namespace Tests\Feature\Admin;

use App\Activity\ActivityAction;
use App\Models\Activity;
use App\Models\Role;
use App\Models\SiteUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CrossSite;
use Tests\TestCase;

class ActivityExportTest extends TestCase
{
    use CrossSite, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->asSite($this->defaultSite());
    }

    private function memberAs(string $role): User
    {
        $user = User::factory()->create();
        SiteUser::query()->where('user_id', $user->id)->update(['role_id' => Role::builtIn($role)->id]);

        return $user;
    }

    private function row(string $name, string $subject, string $action = ActivityAction::LOGIN): void
    {
        Activity::query()->create(['action' => $action, 'actor_name' => $name, 'subject_label' => $subject]);
    }

    /**
     * @return list<list<string>>
     */
    private function download(array $filters = []): array
    {
        $response = $this->actingAs($this->memberAs(Role::ADMINISTRATOR))
            ->get(route('admin.activity.export', $filters))
            ->assertOk()
            ->assertDownload();

        $csv = $response->streamedContent();
        $this->assertStringStartsWith("\u{FEFF}", $csv);

        return array_map(fn (string $line) => str_getcsv($line, escape: ''), explode("\r\n", trim(substr($csv, 3))));
    }

    public function test_it_needs_the_ability_to_view_activity()
    {
        $this->actingAs($this->memberAs(Role::EDITOR))->get(route('admin.activity.export'))->assertForbidden();
    }

    public function test_the_filtered_rows_of_this_site_are_listed_newest_first()
    {
        $this->asSite($this->makeSite('other.example'));
        $this->row('Stranger', 'elsewhere');

        $this->asSite($this->defaultSite());
        $this->row('Rina', 'first');
        $this->row('Rina', 'second');
        $this->row('Rina', 'a role', ActivityAction::ROLE_DELETED);

        $rows = $this->download(['group' => 'Sign-in']);

        $this->assertSame(['Time (UTC)', 'Person', 'Event', 'Subject', 'Details', 'Network address'], $rows[0]);
        $this->assertSame(['second', 'first'], array_column(array_slice($rows, 1), 3));
    }

    public function test_every_formula_in_one_cell_is_written_as_plain_text()
    {
        $this->row('=1;=1+1', '-;=WEBSERVICE(A1)');
        $this->row('x;"=1+1;y', "+62\n=1");
        $this->row('＝1', "Budi\t@sum");

        $rows = array_slice($this->download(), 1);

        $this->assertSame(["'＝1", "Budi\t'@sum"], [$rows[0][1], $rows[0][3]]);
        $this->assertSame(['x;"\'=1+1;y', "'+62\n'=1"], [$rows[1][1], $rows[1][3]]);
        $this->assertSame(["'=1;'=1+1", "'-;'=WEBSERVICE(A1)"], [$rows[2][1], $rows[2][3]]);
    }

    public function test_text_a_spreadsheet_would_run_is_written_as_plain_text()
    {
        $this->row('=HYPERLINK("http://evil.example")', '+1');
        $this->row('@sum', '  -2+3"; =cmd');
        $this->row('Rina', 'a; =cmd');

        $rows = array_slice($this->download(), 1);

        $this->assertSame('a; \'=cmd', $rows[0][3]);
        $this->assertSame("'@sum", $rows[1][1]);
        $this->assertSame("'  -2+3\"; '=cmd", $rows[1][3]);
        $this->assertSame('\'=HYPERLINK("http://evil.example")', $rows[2][1]);
        $this->assertSame("'+1", $rows[2][3]);
    }
}

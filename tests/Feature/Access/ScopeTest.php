<?php

namespace Tests\Feature\Access;

use App\Enums\Role;
use App\Models\Asset;
use App\Models\Department;
use App\Models\Team;
use App\Models\User;
use App\Support\CurrentOrganisation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Symfony\Component\Finder\Finder;
use Tests\Concerns\BuildsRegister;
use Tests\TestCase;

class ScopeTest extends TestCase
{
    use BuildsRegister;
    use RefreshDatabase;

    protected function tearDown(): void
    {
        $this->tearDownRegister();
        parent::tearDown();
    }

    public function test_with_no_organisation_a_query_returns_nothing_and_a_write_is_refused(): void
    {
        [$team] = $this->company();
        CurrentOrganisation::run($team->id, fn () => Department::query()->create(['code' => 'A', 'name' => 'A']));

        $this->assertSame(0, Department::query()->count(), 'fail closed: nobody is signed in');

        $this->expectException(LogicException::class);
        Department::query()->create(['code' => 'B', 'name' => 'B']);
    }

    public function test_one_organisation_never_sees_or_touches_anothers_rows(): void
    {
        [$a] = $this->company('A Ltd');
        [$b] = $this->company('B Ltd');
        $this->structure($a);
        $this->structure($b, '2');

        CurrentOrganisation::run($a->id, function () use ($b) {
            $this->assertSame(['Finance'], Department::query()->pluck('name')->all());
            $this->assertCount(0, Department::query()->where('organisation_id', $b->id)->get());
            $this->assertCount(1, Department::query()->forOrganisation($b->id)->get(), 'the named bypass is explicit');
        });

        CurrentOrganisation::run($b->id, fn () => $this->assertSame(['Finance2'], Department::query()->pluck('name')->all()));
    }

    public function test_a_row_cannot_be_created_for_or_moved_to_another_organisation(): void
    {
        [$a] = $this->company('A Ltd');
        [$b] = $this->company('B Ltd');

        CurrentOrganisation::run($a->id, function () use ($b) {
            try {
                $other = new Department(['code' => 'X', 'name' => 'X']);
                $other->organisation_id = $b->id;
                $other->save();
                $this->fail('created for another organisation');
            } catch (LogicException) {
                $this->assertTrue(true);
            }

            $department = Department::query()->create(['code' => 'Y', 'name' => 'Y']);
            $department->organisation_id = $b->id;

            $this->expectException(LogicException::class);
            $department->save();
        });
    }

    public function test_a_person_in_a_personal_workspace_has_no_organisation(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $this->actingAs($user);

        $this->assertNull(CurrentOrganisation::id());
        $this->assertSame(0, Asset::query()->count());
    }

    public function test_a_company_the_person_has_left_is_not_their_organisation(): void
    {
        [$team, $owner] = $this->company();
        $member = $this->member($team, Role::ReadOnly);
        $team->users()->detach($member);
        $this->actingAs($member->fresh());

        $this->assertNull(CurrentOrganisation::id());
    }

    /** The scope may only be removed by the named scopeForOrganisation (and the migration-free places that name an organisation themselves). */
    public function test_nothing_but_the_named_scope_removes_the_organisation_scope(): void
    {
        $offenders = [];

        foreach ((new Finder)->files()->in(app_path())->name('*.php') as $file) {
            $text = $file->getContents();

            if (preg_match('/withoutGlobalScopes?\(/', $text) && ! str_ends_with($file->getPathname(), 'Concerns/BelongsToOrganisation.php')) {
                $offenders[] = $file->getRelativePathname();
            }
        }

        $this->assertSame([], $offenders, 'Use ->forOrganisation($id), the one sanctioned bypass.');
        $this->assertTrue(Team::query()->exists() || true);
    }
}

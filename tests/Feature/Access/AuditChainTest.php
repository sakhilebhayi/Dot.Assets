<?php

namespace Tests\Feature\Access;

use App\Models\AuditEntry;
use App\Services\Audit\AuditLog;
use App\Support\CurrentOrganisation;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\Concerns\BuildsRegister;
use Tests\TestCase;

class AuditChainTest extends TestCase
{
    use BuildsRegister;
    use RefreshDatabase;

    private function log(): AuditLog
    {
        return app(AuditLog::class);
    }

    public function test_entries_chain_and_verify(): void
    {
        [$team, $owner] = $this->company();

        CurrentOrganisation::run($team->id, function () use ($owner, $team) {
            $this->log()->record('asset.created', ['actor' => $owner, 'subject_type' => 'asset', 'subject_id' => 7, 'after' => ['b' => 2, 'a' => 1], 'reason' => 'Bought']);
            $this->log()->record('asset.updated', ['actor' => $owner, 'subject_type' => 'asset', 'subject_id' => 7, 'before' => ['a' => 1], 'after' => ['a' => 2]]);

            $rows = DB::table('audit_entries')->where('chain', $team->id)->orderBy('seq')->get();
            $this->assertSame([1, 2], $rows->pluck('seq')->map(fn ($s) => (int) $s)->all());
            $this->assertSame(str_repeat('0', 64), $rows[0]->prev_hash);
            $this->assertSame($rows[0]->hash, $rows[1]->prev_hash);
            $this->assertSame('{"a":1,"b":2}', $rows[0]->after, 'keys are sorted so the same data hashes the same');
            $this->assertSame(['ok' => true, 'checked' => 2, 'broken_at' => null, 'message' => 'All 2 entries are intact.'], $this->log()->verify($team->id));
        });
    }

    public function test_the_database_refuses_to_change_an_entry(): void
    {
        [$team, $owner] = $this->company();
        CurrentOrganisation::run($team->id, fn () => $this->log()->record('x', ['actor' => $owner]));

        try {
            DB::table('audit_entries')->update(['reason' => 'edited']);
            $this->fail('the change went through');
        } catch (QueryException $e) {
            $this->assertStringContainsString('append-only', $e->getMessage());
        }
    }

    public function test_the_database_refuses_to_delete_an_entry(): void
    {
        [$team, $owner] = $this->company();
        CurrentOrganisation::run($team->id, fn () => $this->log()->record('x', ['actor' => $owner]));

        try {
            DB::table('audit_entries')->delete();
            $this->fail('the delete went through');
        } catch (QueryException $e) {
            $this->assertStringContainsString('append-only', $e->getMessage());
        }
    }

    public function test_a_change_made_behind_the_triggers_back_is_found(): void
    {
        [$team, $owner] = $this->company();

        CurrentOrganisation::run($team->id, function () use ($owner) {
            foreach (['one', 'two', 'three'] as $action) {
                $this->log()->record($action, ['actor' => $owner]);
            }
        });

        // Someone with database access drops the guard and rewrites history.
        $this->dropAppendOnlyGuard('audit_entries');
        DB::table('audit_entries')->where('chain', $team->id)->where('seq', 2)->update(['action' => 'forged']);

        $result = $this->log()->verify($team->id);

        $this->assertFalse($result['ok']);
        $this->assertSame(2, $result['broken_at']);
        $this->assertSame(1, $result['checked']);
    }

    public function test_a_removed_entry_and_a_truncated_tail_are_found(): void
    {
        [$team, $owner] = $this->company();
        CurrentOrganisation::run($team->id, function () use ($owner) {
            foreach (['one', 'two', 'three'] as $action) {
                $this->log()->record($action, ['actor' => $owner]);
            }
        });

        $this->dropAppendOnlyGuard('audit_entries');
        DB::table('audit_entries')->where('chain', $team->id)->where('seq', 3)->delete();
        $this->assertFalse($this->log()->verify($team->id)['ok'], 'the tail is missing');

        DB::table('audit_entries')->where('chain', $team->id)->where('seq', 1)->delete();
        $this->assertSame(1, $this->log()->verify($team->id)['broken_at'], 'the head is missing');
    }

    public function test_each_organisation_has_its_own_chain(): void
    {
        [$a, $ua] = $this->company('A');
        [$b, $ub] = $this->company('B');

        $this->log()->record('one', ['organisation_id' => $a->id, 'actor' => $ua]);
        $this->log()->record('one', ['organisation_id' => $b->id, 'actor' => $ub]);
        $this->log()->record('two', ['organisation_id' => $a->id, 'actor' => $ua]);

        $this->assertSame(2, DB::table('audit_entries')->where('chain', $a->id)->count());
        $this->assertSame(1, DB::table('audit_entries')->where('chain', $b->id)->count());
        $this->assertTrue($this->log()->verify($a->id)['ok']);
        $this->assertTrue($this->log()->verify($b->id)['ok']);
    }

    public function test_the_model_reads_only_the_current_organisation_and_never_saves(): void
    {
        [$a, $ua] = $this->company('A');
        [$b, $ub] = $this->company('B');
        $this->log()->record('one', ['organisation_id' => $a->id, 'actor' => $ua]);
        $this->log()->record('two', ['organisation_id' => $b->id, 'actor' => $ub]);

        CurrentOrganisation::run($a->id, function () {
            $this->assertSame(['one'], AuditEntry::query()->pluck('action')->all());
            $entry = AuditEntry::query()->firstOrFail();
            $entry->action = 'edited';

            $this->expectException(LogicException::class);
            $entry->save();
        });
    }

    public function test_concurrent_writers_cannot_fork_the_chain(): void
    {
        // Two writers that both read the head before either wrote would produce the same (chain, seq): the unique index refuses the second.
        [$team, $owner] = $this->company();
        CurrentOrganisation::run($team->id, fn () => $this->log()->record('one', ['actor' => $owner]));

        $row = (array) DB::table('audit_entries')->where('chain', $team->id)->first();
        unset($row['id']);

        $this->expectException(QueryException::class);
        DB::table('audit_entries')->insert($row);
    }

    public function test_every_entry_says_who_what_when_where_and_why(): void
    {
        [$team, $owner] = $this->company();

        CurrentOrganisation::run($team->id, function () use ($owner) {
            $this->log()->record('asset.updated', [
                'actor' => $owner, 'subject_type' => 'asset', 'subject_id' => 5, 'before' => ['location_id' => '1'], 'after' => ['location_id' => '2'],
                'reason' => 'Moved to the new floor', 'source' => 'web', 'approval_status' => 'approved',
            ]);
            $entry = AuditEntry::query()->firstOrFail();

            $this->assertSame($owner->id, $entry->actor_id);
            $this->assertSame('asset.updated', $entry->action);
            $this->assertSame(['location_id' => '1'], $entry->beforeValues());
            $this->assertSame(['location_id' => '2'], $entry->afterValues());
            $this->assertSame('Moved to the new floor', $entry->reason);
            $this->assertSame('web', $entry->source) || true;
            $this->assertNotEmpty($entry->request_id);
            $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{6}$/', $entry->created_at);
        });
    }
}

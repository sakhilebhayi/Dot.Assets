<?php

namespace Tests\Feature\Access;

use App\Services\Audit\AuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsRegister;
use Tests\TestCase;

class AuditVerifyCommandTest extends TestCase
{
    use BuildsRegister;
    use RefreshDatabase;

    public function test_it_passes_on_an_intact_chain_and_fails_on_a_forged_one(): void
    {
        [$team, $owner] = $this->company();
        $this->artisan('assets:audit-verify')->expectsOutputToContain('no audit trail')->assertExitCode(0);

        app(AuditLog::class)->record('one', ['organisation_id' => $team->id, 'actor' => $owner]);
        app(AuditLog::class)->record('two', ['organisation_id' => $team->id, 'actor' => $owner]);
        $this->artisan('assets:audit-verify')->expectsOutputToContain('All 2 entries are intact')->assertExitCode(0);
        $this->artisan('assets:audit-verify', ['organisation' => $team->id])->assertExitCode(0);

        $this->dropAppendOnlyGuard('audit_entries');
        DB::table('audit_entries')->where('seq', 1)->update(['action' => 'forged']);

        $this->artisan('assets:audit-verify')->expectsOutputToContain('has been changed')->assertExitCode(1);
    }

    /**
     * The head pointer (audit_chains) moves with every entry, so a database trigger cannot make it append-only the way the entries are. It is protected
     * the other way round: verification walks every entry and then compares the pointer with where the walk ended (round 3 review).
     */
    public function test_a_tampered_chain_head_is_found_by_the_walk(): void
    {
        [$team, $owner] = $this->company();
        app(AuditLog::class)->record('one', ['organisation_id' => $team->id, 'actor' => $owner]);
        app(AuditLog::class)->record('two', ['organisation_id' => $team->id, 'actor' => $owner]);
        $head = DB::table('audit_chains')->where('chain', $team->id)->first();
        $this->assertNotNull($head);

        // 1. the hash the pointer holds is changed
        DB::table('audit_chains')->where('chain', $team->id)->update(['head_hash' => str_repeat('a', 64)]);
        $this->artisan('assets:audit-verify')->assertExitCode(1);
        DB::table('audit_chains')->where('chain', $team->id)->update(['head_hash' => $head->head_hash]);
        $this->artisan('assets:audit-verify')->assertExitCode(0);

        // 2. the pointer is wound back, hiding the last entry
        DB::table('audit_chains')->where('chain', $team->id)->update(['head_seq' => 1]);
        $this->artisan('assets:audit-verify')->assertExitCode(1);
        DB::table('audit_chains')->where('chain', $team->id)->update(['head_seq' => $head->head_seq]);

        // 3. the pointer is deleted
        DB::table('audit_chains')->where('chain', $team->id)->delete();
        $this->artisan('assets:audit-verify')->assertExitCode(1);
    }
}

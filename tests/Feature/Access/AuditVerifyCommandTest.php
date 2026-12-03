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
}

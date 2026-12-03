<?php

namespace Tests\Feature\Register;

use App\Enums\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsRegister;
use Tests\TestCase;

/** The register's screens, opened as the people who are meant to (and are not meant to) see them. */
class PagesTest extends TestCase
{
    use BuildsRegister;
    use RefreshDatabase;

    protected function tearDown(): void
    {
        $this->tearDownRegister();
        parent::tearDown();
    }

    public function test_the_register_list_and_detail_render_for_an_administrator(): void
    {
        $this->withoutExceptionHandling();
        [$team] = $this->company();
        $admin = $this->member($team, Role::SystemAdministrator);
        $approver = $this->member($team, Role::AssetManager);
        $asset = $this->approvedAsset($team, $admin, $approver, ['description' => 'Visible laptop']);

        $this->actingAs($admin)->get('/assets')->assertOk()->assertSee('Visible laptop');
        $this->actingAs($admin)->get('/assets/'.$asset->id)->assertOk()->assertSee('Visible laptop');
    }
}

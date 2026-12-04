<?php

namespace Tests\Feature;

use App\Support\CentralSignIn;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Found on the first production deploy: with DOTSSO_ENABLED=true and public sign-up closed (the production setup), the
 * signed-out header asked for the route named "register", which does not exist, and every signed-out page was a 500.
 */
class GuestPagesWithCentralSignInTest extends TestCase
{
    use RefreshDatabase;

    /** Production has public sign-up closed (ALLOW_REGISTRATION unset), so the route named "register" is not defined there. */
    private function closeSignUp(): void
    {
        $routes = new RouteCollection;

        foreach (Route::getRoutes() as $route) {
            if ($route->getName() !== 'register') {
                $routes->add($route);
            }
        }

        $routes->refreshNameLookups();
        Route::setRoutes($routes);
        $this->assertFalse(Route::has('register'));
    }

    public function test_the_signed_out_home_page_answers_with_central_sign_in_on_and_sign_up_closed(): void
    {
        $this->closeSignUp();
        config(['dotsso.enabled' => true]);

        $this->get('/')->assertOk()->assertSee('Create account')->assertSee('Sign in');
    }

    public function test_the_signed_out_home_page_answers_with_central_sign_in_off_and_sign_up_closed(): void
    {
        $this->closeSignUp();
        config(['dotsso.enabled' => false]);

        $this->get('/')->assertOk()->assertSee('Sign in');
    }

    public function test_create_account_never_names_a_route_that_does_not_exist(): void
    {
        $this->closeSignUp();
        config(['dotsso.enabled' => false]);

        $this->assertSame(CentralSignIn::login(), CentralSignIn::register());
    }
}

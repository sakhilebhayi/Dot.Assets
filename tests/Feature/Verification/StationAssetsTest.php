<?php

namespace Tests\Feature\Verification;

use PHPUnit\Framework\TestCase;

/** The station's service worker is a static file, so its rules are checked here: what it may answer, and that it never touches the data endpoints. */
class StationAssetsTest extends TestCase
{
    private function worker(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3).'/public/station-sw.js');
    }

    public function test_the_service_worker_only_answers_the_station_page_and_static_files(): void
    {
        $sw = $this->worker();

        $this->assertStringContainsString("request.method !== 'GET'", $sw);
        $this->assertStringContainsString('url.origin !== self.location.origin', $sw);
        $this->assertStringContainsString('/^\/verification\/\d+\/station\/?$/', $sw);
        $this->assertStringContainsString('(build|dot-ui|images|fonts)', $sw);
    }

    public function test_the_service_worker_never_names_the_data_endpoints(): void
    {
        $sw = $this->worker();

        foreach (['/verification/sync', 'manifest', 'photos', 'report'] as $endpoint) {
            $this->assertStringNotContainsString($endpoint, str_replace('a `/verification/` scope', '', preg_replace('#/\*.*?\*/#s', '', $sw)), $endpoint);
        }
    }

    public function test_the_service_worker_is_small_self_contained_and_uses_no_eval(): void
    {
        $sw = $this->worker();

        $this->assertLessThan(4000, strlen($sw));
        $this->assertDoesNotMatchRegularExpression('/\beval\s*\(|new Function|importScripts/', $sw);
        $this->assertStringContainsString('skipWaiting', $sw);
        $this->assertStringContainsString('clients.claim', $sw);
    }

    public function test_the_script_registers_the_worker_from_the_root_with_a_narrow_scope(): void
    {
        $js = (string) file_get_contents(dirname(__DIR__, 3).'/resources/js/station.js');

        $this->assertStringContainsString("register('/station-sw.js', { scope: '/verification/' })", $js);
        $this->assertStringContainsString("'X-XSRF-TOKEN'", $js);
        $this->assertStringNotContainsString('innerHTML', $js, 'register text is always set as text, never as HTML');
    }
}

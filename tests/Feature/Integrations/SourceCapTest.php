<?php

namespace Tests\Feature\Integrations;

use App\Services\Integrations\Sources\HttpsSource;
use Tests\TestCase;

/** EA review F6: the download cap stops a transfer while it streams, not only after the whole file is on disk. */
class SourceCapTest extends TestCase
{
    public function test_the_progress_hook_stops_a_transfer_that_passes_the_cap_and_lets_one_inside_it_finish(): void
    {
        $stop = HttpsSource::overCap(1000);

        $this->assertSame(0, $stop(null, 5000, 500, 0, 0));
        $this->assertSame(0, $stop(null, 0, 1000, 0, 0), 'exactly the cap is allowed');
        $this->assertSame(1, $stop(null, 0, 1001, 0, 0), 'a server that sends more than it said, or says nothing, is cut off');
    }

    public function test_the_curl_options_carry_the_cap_and_turn_progress_reporting_on(): void
    {
        $options = HttpsSource::capOptions(2048);

        $this->assertSame(2048, $options[CURLOPT_MAXFILESIZE]);
        $this->assertFalse($options[CURLOPT_NOPROGRESS]);
        $this->assertInstanceOf(\Closure::class, $options[CURLOPT_PROGRESSFUNCTION]);
    }
}

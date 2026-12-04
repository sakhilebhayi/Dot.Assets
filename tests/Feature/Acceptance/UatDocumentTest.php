<?php

namespace Tests\Feature\Acceptance;

use Tests\TestCase;

/** The UAT document and the automated scenarios may not drift apart: all twenty exist, once, and each one the document names is a real test. */
class UatDocumentTest extends TestCase
{
    public function test_the_document_names_twenty_scenarios_and_each_has_its_test(): void
    {
        $doc = (string) file_get_contents(base_path('docs/uat/ACCEPTANCE.md'));
        preg_match_all('/`(\w+)::(test_scenario_(\d\d)_\w+)`/', $doc, $m, PREG_SET_ORDER);

        $this->assertCount(20, $m, 'the document lists twenty scenarios');
        $this->assertSame(range(1, 20), array_map(fn ($x) => (int) $x[3], $m), 'in order, once each');

        foreach ($m as [, $class, $method]) {
            $fqcn = 'Tests\\Feature\\Acceptance\\'.$class;
            $this->assertTrue(class_exists($fqcn), "{$class} exists");
            $this->assertTrue(method_exists($fqcn, $method), "{$class}::{$method} exists");
        }
    }

    public function test_there_are_no_scenario_tests_the_document_does_not_list(): void
    {
        $doc = (string) file_get_contents(base_path('docs/uat/ACCEPTANCE.md'));
        $found = 0;

        foreach (glob(base_path('tests/Feature/Acceptance/*Test.php')) as $file) {
            preg_match_all('/function (test_scenario_\d\d_\w+)/', (string) file_get_contents($file), $m);

            foreach ($m[1] as $method) {
                $found++;
                $this->assertStringContainsString($method, $doc, "{$method} is not in docs/uat/ACCEPTANCE.md");
            }
        }

        $this->assertSame(20, $found);
    }
}

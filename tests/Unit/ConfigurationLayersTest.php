<?php

declare(strict_types=1);

namespace CCS\Tests\Unit;

use CCS\Api\Problem;
use CCS\Configuration\ConfigurationLayers;
use PHPUnit\Framework\TestCase;

final class ConfigurationLayersTest extends TestCase
{
    public function testAllBranchesAndAssignmentsAreValidatedBeforeCommit(): void
    {
        $template = json_decode('{"clientIds":{"reader":{}}}');
        foreach ([
            '[]', '{"layers":[],"assignments":{}}', '{"layers":{},"assignments":[]}',
            '{"layers":{},"assignments":{},"unknown":true}',
            '{"layers":{"":{"values":{}}},"assignments":{}}',
            '{"layers":{"a":{"values":[]}},"assignments":{}}',
            '{"layers":{"a":{"values":{},"parent":null}},"assignments":{}}',
            '{"layers":{"a":{"values":{},"parent":"absent"}},"assignments":{}}',
            '{"layers":{"a":{"values":{},"parent":"a"}},"assignments":{}}',
            '{"layers":{"a":{"values":{"clientIds":{}}}},"assignments":{}}',
            '{"layers":{},"assignments":{"reader":"missing"}}',
            '{"layers":{"a":{"values":{}}},"assignments":{"missing":"a"}}',
            '{"layers":{},"assignments":{},"clientParents":null}',
            '{"layers":{},"assignments":{},"clientParents":{"missing":"reader"}}',
            '{"layers":{},"assignments":{},"clientParents":{"reader":5}}',
            '{"layers":{},"assignments":{},"clientParents":{"reader":"missing"}}',
            '{"layers":{},"assignments":{},"clientParents":{"reader":"reader"}}',
            '{"layers":{"a":{"values":{}}},"assignments":{"reader":"a"},"clientParents":{"reader":"reader"}}',
        ] as $json) {
            try {
                ConfigurationLayers::validate(json_decode($json),$template);
                self::fail('Invalid graph accepted: '.$json);
            } catch (Problem $error) {
                self::assertSame('INVALID_INHERITANCE',$error->errors[0]['code']);
            }
        }
    }

    public function testDepthBoundaryIncludesTheAssignedLayer(): void
    {
        $graph = json_decode('{"layers":{"0":{"values":{"ports":[1]}}},"assignments":{"0":"31"}}');
        $template = json_decode('{"clientIds":{"0":{}}}');
        for ($i = 1; $i < 32; ++$i) {
            $graph->layers->{(string)$i} = (object)['parent'=>(string)($i-1),'values'=>(object)[]];
        }
        ConfigurationLayers::validate($graph,$template);
        self::assertEquals((object)['ports'=>[1]],ConfigurationLayers::apply((object)[],$graph,'0'));
        $graph->layers->{'32'} = (object)['parent'=>'31','values'=>(object)[]];
        $this->expectException(Problem::class);
        ConfigurationLayers::validate($graph,$template);
    }

    public function testLayerCapacityIncludesUnassignedLayers(): void
    {
        $graph = json_decode('{"layers":{},"assignments":{}}');
        for ($i = 0; $i < 256; ++$i) {
            $graph->layers->{"layer$i"} = (object)['values' => (object)['index' => $i]];
        }
        $template = (object)['index' => 'base'];
        ConfigurationLayers::validate($graph, $template);
        self::assertSame($template, ConfigurationLayers::apply($template, $graph, 'unassigned'));
        $graph->layers->extra = (object)['values' => (object)[]];
        $this->expectException(Problem::class);
        $this->expectExceptionMessage('up to 256');
        ConfigurationLayers::validate($graph, $template);
    }

    public function testMalformedTemplatesAndUnusableRegistriesAreRejected(): void
    {
        foreach ([
            ['{"layers":{},"assignments":{}}', '[]'],
            ['{"layers":{"west":null},"assignments":{}}', '{}'],
            ['{"layers":{"west":{"values":{},"extra":true}},"assignments":{}}', '{}'],
            ['{"layers":{},"assignments":{"a":"west"}}', '{"clientIds":[]}'],
            ['{"layers":{},"assignments":{"a":false}}', '{"clientIds":{"a":{}}}'],
            ['{"layers":{},"assignments":{},"clientParents":{}}', '{"clientIds":[]}'],
        ] as [$graph, $document]) {
            try {
                ConfigurationLayers::validate(json_decode($graph), json_decode($document));
                self::fail('Invalid template or registry accepted.');
            } catch (Problem $error) {
                self::assertSame('INVALID_INHERITANCE', $error->errors[0]['code']);
            }
        }
    }

    public function testResolutionRejectsIncompleteStoredAssignments(): void
    {
        foreach ([
            '{}', '{"assignments":[]}', '{"assignments":{"a":false}}',
            '{"assignments":{"a":"west"},"layers":null}',
            '{"assignments":{"a":"west"},"layers":{}}',
            '{"assignments":{"a":"west"},"layers":{"west":{"values":null}}}',
            '{"assignments":{"a":"west"},"layers":{"west":{"values":{},"parent":null}}}',
        ] as $stored) {
            try {
                ConfigurationLayers::apply((object)[], json_decode($stored), 'a');
                self::fail('Incomplete stored layer was used.');
            } catch (Problem $error) {
                self::assertSame('INVALID_INHERITANCE', $error->errors[0]['code']);
            }
        }
    }
}

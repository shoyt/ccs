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
}

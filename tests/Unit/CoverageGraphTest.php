<?php

declare(strict_types=1);

namespace CCS\Tests\Unit;

use CCS\Tests\Coverage\BranchGraph;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once dirname(__DIR__).'/coverage/BranchGraph.php';

final class CoverageGraphTest extends TestCase
{
    private function graph(int $first, int $second, int $third, int $taken): array
    {
        $leaf = ['line_start'=>12,'line_end'=>12,'out'=>[2147483645],'out_hit'=>[1]];
        return ['choose'=>['branches'=>[
            $first=>['line_start'=>11,'line_end'=>11,'out'=>[$second,$third],
                'out_hit'=>[(int)($taken === 0),(int)($taken === 1)],'hit'=>1],
            $second=>$leaf+['hit'=>(int)($taken === 0)],
            $third=>$leaf+['hit'=>(int)($taken === 1)],
        ]]];
    }

    public function testRenumberedOffsetsPreserveBothDistinctExitsAndTheirHits(): void
    {
        $a = BranchGraph::measure($this->graph(0,4,10,0));
        $b = BranchGraph::measure($this->graph(0,6,12,1));
        BranchGraph::check('fixture.php',$a['graphSha256'],$b['graphSha256']);
        self::assertSame(['choose@0>0:1'=>true,'choose@0>1:2'=>false],$a['decisionEdges']);
        self::assertSame(['choose@0>0:1'=>false,'choose@0>1:2'=>true],$b['decisionEdges']);
        self::assertSame(['choose@0'=>true,'choose@1'=>true,'choose@2'=>false],$a['branches']);
    }

    public function testChangedControlFlowOrSourceLocationCannotBeMerged(): void
    {
        $original = $this->graph(0,4,10,0);
        $digest = BranchGraph::measure($original)['graphSha256'];
        foreach ([['out',[10,4]],['line_start',9]] as [$field,$value]) {
            $changed = $original;
            $changed['choose']['branches'][0][$field] = $value;
            try {
                BranchGraph::check('fixture.php',$digest,BranchGraph::measure($changed)['graphSha256']);
                self::fail('Incompatible coverage receipts merged.');
            } catch (RuntimeException $error) {
                self::assertSame('Coverage control-flow graph mismatch for fixture.php.',$error->getMessage());
            }
        }
    }

    public function testOnlyAnExitBlocksEndingLineMayDifferBetweenVerifiedReceipts(): void
    {
        $graph = $this->graph(0,4,10,0);
        $a = BranchGraph::measure($graph);
        $graph['choose']['branches'][4]['line_end']++;
        $b = BranchGraph::measure($graph);
        self::assertNotSame($a['graphSha256'],$b['graphSha256']);
        BranchGraph::check('fixture.php',$a['graphSha256'],$b['graphSha256'],$a['shape'],$b['shape']);
        $graph['choose']['branches'][0]['line_end']++;
        $c = BranchGraph::measure($graph);
        $this->expectException(RuntimeException::class);
        BranchGraph::check('fixture.php',$a['graphSha256'],$c['graphSha256'],$a['shape'],$c['shape']);
    }

    public function testEmptyRuntimeGraphReportsTheMissingBlockAndStillFails(): void
    {
        $expected = BranchGraph::measure($this->graph(0,4,10,0));
        $empty = BranchGraph::measure([]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('"inventoryBlocks":3,"observedBlocks":0,"firstDifferentBlock":"choose@0"');
        BranchGraph::check('fixture.php',$expected['graphSha256'],$empty['graphSha256'],$expected['shape'],$empty['shape']);
    }
}

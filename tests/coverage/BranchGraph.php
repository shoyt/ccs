<?php

declare(strict_types=1);

namespace CCS\Tests\Coverage;

use RuntimeException;

final class BranchGraph
{
    public static function measure(array $functions): array
    {
        $blocks = $edges = $shape = [];
        foreach ($functions as $name=>$function) {
            $branches = $function['branches'];
            ksort($branches,SORT_NUMERIC);
            $ordinals = array_flip(array_keys($branches));
            foreach ($branches as $offset=>$branch) {
                $id = "$name@".$ordinals[$offset];
                $blocks[$id] = $branch['hit'] > 0;
                $targets = [];
                foreach ($branch['out'] as $slot=>$target) {
                    // A target outside the function (such as Xdebug's exit sentinel) retains its own identity.
                    $targets[$slot] = $ordinals[$target] ?? "external:$target";
                    if (count($branch['out']) > 1) {
                        $edges["$id>$slot:".$targets[$slot]] = $branch['out_hit'][$slot] > 0;
                    }
                }
                $shape[$id] = [$branch['line_start'],$branch['line_end'],$targets];
            }
        }
        ksort($shape,SORT_STRING);
        return ['graphSha256'=>hash('sha256',json_encode($shape,JSON_THROW_ON_ERROR)),
            'branches'=>$blocks,'decisionEdges'=>$edges,'shape'=>$shape];
    }

    public static function check(string $file, mixed $inventory, mixed $observed, array $expected = [], array $actual = []): void
    {
        if (!is_string($observed) || !preg_match('/^[a-f0-9]{64}$/D',$observed) || $inventory !== $observed) {
            // Xdebug can attribute the final opcode of a multi-line return to either
            // source line. Only a block whose sole successor is EXIT can use this rule.
            if ($actual && hash('sha256',json_encode($actual,JSON_THROW_ON_ERROR)) === $observed
                && hash('sha256',json_encode($expected,JSON_THROW_ON_ERROR)) === $inventory) {
                $normalized = $actual;
                foreach ($actual as $id=>$block) {
                    if ($block[2] === ['external:2147483645'] && isset($expected[$id])) {
                        $normalized[$id][1] = $expected[$id][1];
                    }
                }
                if ($normalized === $expected) {return;}
            }
            $message = "Coverage control-flow graph mismatch for $file.";
            if ($expected || $actual) {
                $detail = ['inventory'=>$inventory,'observed'=>$observed,
                    'inventoryBlocks'=>count($expected),'observedBlocks'=>count($actual)];
                foreach ($expected + $actual as $block=>$_) {
                    if (($expected[$block] ?? null) !== ($actual[$block] ?? null)) {
                        $detail += ['firstDifferentBlock'=>$block,'expected'=>$expected[$block] ?? null,
                            'actual'=>$actual[$block] ?? null];
                        break;
                    }
                }
                $message .= ' '.json_encode($detail,JSON_THROW_ON_ERROR);
            }
            throw new RuntimeException($message);
        }
    }
}

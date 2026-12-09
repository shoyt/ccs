<?php

declare(strict_types=1);

namespace CCS\Tests\Unit;

use CCS\Configuration\Pointer;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

final class PointerPropertyTest extends TestCase
{
    public function testPointersRejectRelativePathsAndTraversalBeyondScalarValues(): void
    {
        foreach ([['index','INVALID_PATH'],['/0/key','PATH_NOT_FOUND']] as [$pointer,$reason]) {
            try {
                Pointer::read([42],$pointer);
                self::fail('Unexpected pointer resolution.');
            } catch (\CCS\Api\Problem $problem) {
                self::assertSame($reason,$problem->errors[0]['code']);
            }
        }
    }

    public function testNestedKeysRoundTripAndExclusionNeverMutatesSource(): void
    {
        $rng = new Randomizer(new Mt19937(786));
        $alphabet = ['~','/','0','猫','','1','a',' '];
        for ($i=0; $i<200; ++$i) {
            $key = '';
            for ($j=0; $j<5; ++$j) {
                $key .= $alphabet[$rng->getInt(0, count($alphabet)-1)];
            }
            $pointer = '/' . str_replace(['~','/'], ['~0','~1'], $key) . '/0';
            $document = (object)[$key=>[null,42]];
            self::assertNull(Pointer::read($document, $pointer));
            self::assertSame([42], Pointer::exclude($document, Pointer::tokens($pointer))->{$key});
            self::assertSame([null,42], $document->{$key});
        }
    }
}

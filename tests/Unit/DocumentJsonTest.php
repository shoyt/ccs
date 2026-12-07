<?php

declare(strict_types=1);

namespace CCS\Tests\Unit;

use CCS\Configuration\DocumentJson;
use CCS\Configuration\JsonNumber;
use CCS\Configuration\Pointer;
use CCS\Configuration\ConfigurationWrite;
use JsonException;
use PHPUnit\Framework\TestCase;

final class DocumentJsonTest extends TestCase
{
    public function testNativeNumbersAndWhitespaceInStrictMode(): void
    {
        $value = DocumentJson::decode('[1.5, null]  ', uniqueMembers:true);
        self::assertSame([1.5, null], $value);
        self::assertSame('[1.5,null]', DocumentJson::encode($value));
    }

    public function testIncompleteDocumentWithEscapedControlKeyIsRejected(): void
    {
        $this->expectException(\JsonException::class);
        DocumentJson::decode('{"\u0000key":');
    }

    public function testInvalidExactNumberIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new \CCS\Configuration\JsonNumber('01');
    }

    public function testStrictMemberNamesAreScopedToEachObject(): void
    {
        $json = '{"list":[{"a":null},{"a":true}],"text":"{\"a\":1}","number":123456789012345678901}';
        self::assertSame($json,DocumentJson::encode(DocumentJson::decode($json,uniqueMembers:true)));
        foreach (['{"a":1,"\u0061":2}','{"d":[{"\u0000key":null,"\u0000key":1}]}','{"0":1,"0":2}'] as $input) {
            try {
                DocumentJson::decode($input,uniqueMembers:true);
                self::fail('Expected rejection of an ambiguous document.');
            } catch (JsonException $error) {
                self::assertSame('Duplicate JSON member.',$error->getMessage());
            }
        }
    }
    public function testNumbersSurviveStorageAlongsideOrdinaryStringsAndKeys(): void
    {
        $json = '{"123.4500":"\"2e400\"","numbers":[92233720368547758080,-92233720368547758081,0.123456789012345678901,1e999,-1e-999,42,0.5],"nested":{"0":92233720368547758081}}';
        $document = DocumentJson::decode($json);
        self::assertInstanceOf(JsonNumber::class, $document->numbers[0]);
        self::assertSame(42, $document->numbers[5]);
        self::assertSame(0.5, $document->numbers[6]);
        self::assertSame($json, DocumentJson::encode($document));
        self::assertSame('1e999', DocumentJson::encode(DocumentJson::decode('1e999')));
    }

    public function testMalformedDocumentFailsEvenIfItContainsAnExactNumber(): void
    {
        $this->expectException(JsonException::class);
        DocumentJson::decode('[92233720368547758081,1e]');
    }

    public function testControlCharacterKeysRemainDistinctThroughMergeAndPointers(): void
    {
        $json = '{"\u0000id":1,"\u0001id":2,"s":"\u0000text","quote":"\"\\\u0001","nested":{"\u0001\u0000":92233720368547758081}}';
        $initial = DocumentJson::decode($json);
        self::assertSame($json, DocumentJson::encode($initial));
        $merged = ConfigurationWrite::Partial->apply($initial,DocumentJson::decode('{"\u0000id":null,"\u0000new":null}'));
        self::assertNull(Pointer::read($merged,"/\0new"));
        self::assertNull(Pointer::read($merged,"/\0id"));
        self::assertSame(2,Pointer::read($merged,"/\x01id"));
        self::assertSame('92233720368547758081',DocumentJson::encode(Pointer::read($merged,"/nested/\x01\0")));
        self::assertStringNotContainsString('\u0000new',DocumentJson::encode(Pointer::exclude($merged,["\0new"])));
    }
}

<?php

declare(strict_types=1);

namespace CCS\Tests\Unit;

use CCS\Api\Problem;
use CCS\Configuration\Pointer;
use CCS\Configuration\Template;
use PHPUnit\Framework\TestCase;

final class ResolverTest extends TestCase
{
    public function testReservedFieldsEscapingAndIsolation(): void
    {
        $raw = json_decode('{"":{"a/b":[null,{"~":"ok"}]},"nested":{"clientIds":1},"clientIds":{"owner":{},"a":{"$exclude":["//a~1b/0","/absent"],"clientIds":{"leak":1}},"b":{"$exclude":[""]}}}');
        $normalized = Template::normalize($raw, 'owner', static fn () => null);
        self::assertFalse(property_exists($normalized->clientIds, 'owner'));
        self::assertTrue(property_exists($raw->clientIds, 'owner'));
        $view = Template::view($normalized, 'resolved', 'a');
        self::assertSame('ok', Pointer::read($view, '//a~1b/0/~0'));
        self::assertSame(1, Pointer::read($view, '/nested/clientIds'));
        self::assertFalse(property_exists($view, 'clientIds'));
        self::assertNull(Template::view($normalized, 'resolved', 'b'));
        self::assertNull(Pointer::read($raw, '//a~1b/0'));
    }

    public function testSelectionReportsAllErrors(): void
    {
        try {
            Pointer::select([null], (object)['paths'=>['/0','/1','/01','/bad~2']]);
            self::fail('Expected selection to fail.');
        } catch (Problem $e) {
            self::assertSame(400, $e->status);
            self::assertSame(['/1','/01','/bad~2'], array_column($e->errors, 'path'));
        }
    }

    public function testRegistryValidationAndViewBoundaries(): void
    {
        $plain = (object)['value'=>null];
        $uris = [];
        $validate = static function (string $uri) use (&$uris): void { $uris[] = $uri; };
        self::assertSame($plain, Template::normalize($plain, 'owner', $validate));
        $raw = json_decode('{"value":null,"clientIds":{"a":{"$callbackUri":"https://example.test/cb"}}}');
        $normalized = Template::normalize($raw, 'owner', $validate, 1);
        self::assertSame(['https://example.test/cb'], $uris);
        self::assertSame($normalized, Template::view($normalized, 'template', null));
        self::assertEquals($plain, Template::view($normalized, 'base', null));
        foreach ([
            ['{"clientIds":[]}', 'INVALID_CLIENTS'],
            ['{"clientIds":{"a":{},"b":{}}}', 'INVALID_CLIENTS'],
            ['{"clientIds":{"a":false}}', 'INVALID_OVERLAY'],
            ['{"clientIds":{"a":{"$exclude":"/x"}}}', 'INVALID_EXCLUSION'],
            ['{"clientIds":{"a":{"$exclude":[1]}}}', 'INVALID_EXCLUSION'],
        ] as [$json, $code]) {
            try {
                Template::normalize(json_decode($json), 'owner', $validate, 1);
                self::fail('Malformed client registry accepted.');
            } catch (Problem $e) {
                self::assertSame(400, $e->status);
                self::assertSame($code, $e->errors[0]['code']);
            }
        }
        foreach ([[null, 400], ['missing', 404]] as [$client, $status]) {
            try {
                Template::view($normalized, 'resolved', $client);
                self::fail('Resolved an unspecified or missing client.');
            } catch (Problem $e) {
                self::assertSame($status, $e->status);
            }
        }
    }

    public function testSelectionShapeAndNestedArrayExclusion(): void
    {
        $doc = [(object)['visible'=>1,'hidden'=>2]];
        $view = Pointer::exclude($doc, ['0','hidden']);
        self::assertSame($view, Pointer::select($view, (object)[]));
        self::assertSame(1, Pointer::select($view, (object)['path'=>'/0/visible']));
        self::assertEquals((object)['/0/visible'=>1], Pointer::select($view, (object)['paths'=>['/0/visible']]));
        self::assertFalse(property_exists($view[0], 'hidden'));
        self::assertSame(2, $doc[0]->hidden);
        foreach ([['paths'=>[]], ['path'=>'', 'paths'=>['']], ['paths'=>[7]]] as $invalid) {
            try {
                Pointer::select($doc, (object)$invalid);
                self::fail('Invalid selection admitted.');
            } catch (Problem $e) {
                self::assertSame(400, $e->status);
            }
        }
    }
}

<?php

declare(strict_types=1);

namespace CCS\Tests\Unit;

use CCS\Api\Input;
use CCS\Api\Problem;
use CCS\Configuration\ConfigurationWrite;
use CCS\Configuration\DocumentJson;
use CCS\Configuration\JsonNumber;
use CCS\Configuration\Pointer;
use CCS\Configuration\Template;
use PHPUnit\Framework\TestCase;

final class RequestNormalizationTest extends TestCase
{
    public function testViewErrorsDistinguishInvalidRequestsFromUnavailableClients(): void
    {
        $document = (object)['clientIds'=>(object)['reader'=>(object)[]]];
        foreach ([
            [$document, 'unsupported', 'reader', 400, 'INVALID_MODE'],
            [$document, 'resolved', null, 400, 'INVALID_MODE'],
            [$document, 'resolved', 'absent', 404, 'CLIENT_NOT_FOUND'],
            [null, 'resolved', 'reader', 404, 'CLIENT_NOT_FOUND'],
            [(object)['clientIds'=>[]], 'resolved', 'reader', 404, 'CLIENT_NOT_FOUND'],
            [(object)[], 'resolved', 'reader', 404, 'CLIENT_NOT_FOUND'],
        ] as [$stored, $mode, $client, $status, $code]) {
            try {
                Template::view($stored, $mode, $client);
                self::fail('Returned a view for an invalid request or unavailable client.');
            } catch (Problem $error) {
                self::assertSame($status, $error->status);
                self::assertSame($code, $error->errors[0]['code']);
            }
        }
    }

    public function testEmptyOverlayAndExactNumbersSurviveResolutionAndPointerSelection(): void
    {
        $json = '{"empty":{},"list":[],"n":1.2300000000000000001,"clientIds":{"reader":{}}}';
        $stored = DocumentJson::decode($json,uniqueMembers:true);
        $original = DocumentJson::encode($stored);
        $patched = ConfigurationWrite::Partial->apply($stored,(object)[]);
        $view = Template::view($patched,'resolved','reader');
        self::assertSame('{"empty":{},"list":[],"n":1.2300000000000000001}',DocumentJson::encode($view));
        $selection = Pointer::select($view,(object)['paths'=>['','/empty','/list']]);
        self::assertSame(['','/empty','/list'],array_keys(get_object_vars($selection)));
        self::assertSame(DocumentJson::encode($view),DocumentJson::encode($selection->{''}));
        self::assertSame('{}',DocumentJson::encode($selection->{'/empty'}));
        self::assertSame([],$selection->{'/list'});
        self::assertSame($original,DocumentJson::encode($stored));
        self::assertSame($original,DocumentJson::encode($patched));
    }

    public function testStoredExclusionValidationReportsMalformedHistoricalViews(): void
    {
        $hidden = (object)['clientIds'=>(object)['reader'=>(object)['$exclude'=>['']]]];
        self::assertNull(Template::view($hidden,'resolved','reader'));
        foreach ([false, [42]] as $value) {
            $overlay = (object)['$exclude'=>$value];
            $stored = (object)['clientIds'=>(object)['reader'=>$overlay]];
            try {
                Template::view($stored,'resolved','reader');
                self::fail('Resolved a malformed exclusion in a stored view.');
            } catch (Problem $error) {
                self::assertSame(400,$error->status);
                self::assertSame('INVALID_EXCLUSION',$error->errors[0]['code']);
            }
        }
    }

    public function testCanonicalOrderPreservesArrayOrderAndExactNumbers(): void
    {
        $number = new JsonNumber('9007199254740993');
        $source = (object)['z'=>7, 'a'=>[(object)['y'=>null, 'b'=>$number], false]];
        $canonical = Input::canonical($source);
        self::assertSame(['a','z'], array_keys(get_object_vars($canonical)));
        self::assertSame(['b','y'], array_keys(get_object_vars($canonical->a[0])));
        self::assertSame($number, $canonical->a[0]->b);
        self::assertNull($canonical->a[0]->y);
        self::assertFalse($canonical->a[1]);
        self::assertSame(['z','a'], array_keys(get_object_vars($source)));
        self::assertSame([null, false, 1], Input::canonical([null, false, 1]));
        self::assertSame($number, Input::canonical($number));
    }

    public function testIdentifiersNormalizeAndReportTheRejectedField(): void
    {
        $id = strtoupper(Input::uuid());
        self::assertSame(strtolower($id), Input::identifier($id, 'appId'));
        foreach ([['appId',null,'INVALID_APP_ID'], ['ownerId',$id."\n",'INVALID_ID']] as [$field,$invalid,$code]) {
            try {
                Input::identifier($invalid, $field);
                self::fail('Accepted an invalid identifier.');
            } catch (Problem $failure) {
                self::assertSame(400, $failure->status);
                self::assertSame([['code'=>$code,'message'=>"$field must be a UUID."]], $failure->errors);
            }
        }
    }

    public function testMixedPointerErrorsPreserveOrderAndReportBadRequest(): void
    {
        $root = ['a',null];
        self::assertSame($root, Pointer::select($root, (object)['path'=>'']));
        self::assertNull(Pointer::select($root, (object)['path'=>'/1']));
        try {
            Pointer::select($root, (object)['paths'=>['/0','/01',false,'/~2']]);
            self::fail('Path selection returned a partial result.');
        } catch (Problem $failure) {
            self::assertSame(400, $failure->status);
            self::assertSame(['PATH_NOT_FOUND','INVALID_PATH','INVALID_PATH'], array_column($failure->errors,'code'));
            self::assertSame(['/01','/~2'], array_column($failure->errors,'path'));
        }
    }
}

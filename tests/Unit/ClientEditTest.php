<?php

declare(strict_types=1);

namespace CCS\Tests\Unit;

use CCS\Api\Problem;
use CCS\Configuration\ClientEdit;
use CCS\Configuration\ConfigurationLayers;
use CCS\Configuration\DocumentJson;
use CCS\Configuration\Template;
use PHPUnit\Framework\TestCase;
use stdClass;

final class ClientEditTest extends TestCase
{
    public function testEditingOwnResolvedViewPreservesExclusionsAndExactNumbers(): void
    {
        $template = DocumentJson::decode('{"clientIds":{"alice":{"$exclude":["/secret"],"$callbackUri":"https://example.org","nested":{"mine":1,"clear":2}}},"nested":{"upstream":true},"big":12345678901234567890123,"secret":"hidden"}');
        $desired = DocumentJson::decode('{"nested":{"upstream":true,"mine":null},"big":12345678901234567890123,"list":[3,2,1]}');
        $changed = ClientEdit::update($template,null,'alice',$desired);
        self::assertEquals($desired,Template::view($changed,'resolved','alice'));
        self::assertEquals((object)['mine'=>null],$changed->clientIds->alice->nested);
        self::assertFalse(property_exists($changed->clientIds->alice,'big'));
        self::assertEquals(['/secret'],$changed->clientIds->alice->{'$exclude'});
        self::assertEquals('https://example.org',$changed->clientIds->alice->{'$callbackUri'});
        self::assertEquals(2,$template->clientIds->alice->nested->clear);
        $reset = ClientEdit::update($changed,null,'alice',new stdClass());
        self::assertEquals(['$exclude','$callbackUri'],array_keys(get_object_vars($reset->clientIds->alice)));
        self::assertFalse(property_exists(Template::view($reset,'resolved','alice'),'secret'));
    }

    public function testInvalidInputsCannotIntroduceAClient(): void
    {
        foreach ([[null,null], [new stdClass(),null], [(object)['clientIds'=>new stdClass()],null],
            [json_decode('{"clientIds":{"me":{}}}'),[]]] as [$template,$desired]) {
            try {ClientEdit::update($template,null,'me',$desired); self::fail('Edit should be rejected.');}
            catch (Problem $e) {self::assertContains($e->status,[403,400]);}
        }
    }

    public function testEditingAnEmptyInheritedObjectPreservesSiblingAndFutureParentChanges(): void
    {
        $template = DocumentJson::decode('{"group":{},"clientIds":{"dev":{},"alice":{},"bob":{}}}');
        $graph = DocumentJson::decode('{"layers":{},"assignments":{},"clientParents":{"alice":"dev","bob":"dev"}}');
        $desired = DocumentJson::decode('{"group":{"ports":[2,1],"limit":null}}');
        $changed = ClientEdit::update($template, $graph, 'alice', $desired);
        self::assertEquals($desired, $changed->clientIds->alice);
        self::assertEquals(new stdClass(), $template->clientIds->alice);
        $changed->clientIds->dev = DocumentJson::decode('{"group":{"timeout":5,"limit":10}}');
        self::assertEquals(DocumentJson::decode('{"group":{"ports":[2,1],"limit":null,"timeout":5}}'),
            Template::view($changed, 'resolved', 'alice', $graph));
        self::assertEquals($changed->clientIds->dev, Template::view($changed, 'resolved', 'bob', $graph));
        $cleared = ClientEdit::update($changed, $graph, 'alice', DocumentJson::decode('{"group":{}}'));
        self::assertEquals($changed->clientIds->dev, Template::view($cleared, 'resolved', 'alice', $graph));
    }

    public function testClientEditsPreserveRootExclusionAndOwnerMetadata(): void
    {
        $template = DocumentJson::decode('{"internal":true,"clientIds":{"reader":{"$exclude":[""],"$callbackUri":"https://example.org/"}}}');
        $request = DocumentJson::decode('{"clientIds":{"new":{}},"value":"local","$exclude":[],"$callbackUri":"https://other.example/"}');
        $changed = ClientEdit::update($template, null, 'reader', $request);
        self::assertSame(['reader'],array_keys((array)$changed->clientIds));
        self::assertSame([''], $changed->clientIds->reader->{'$exclude'});
        self::assertSame('https://example.org/', $changed->clientIds->reader->{'$callbackUri'});
        self::assertFalse(property_exists($changed->clientIds->reader,'clientIds'));
        self::assertNull(Template::view($changed, 'resolved', 'reader'));
    }

    public function testClientChainDepthAndLayerInheritance(): void
    {
        $registry = new stdClass();
        $parents = new stdClass();
        $graph = json_decode('{"layers":{"region":{"values":{"region":"west"}}},"assignments":{"0":"region"}}');
        $graph->clientParents = $parents;
        for ($n=0;$n<32;++$n) {
            $registry->{(string)$n} = new stdClass();
            if ($n) {$parents->{(string)$n} = (string)($n-1);}
        }
        $template = (object)['clientIds'=>$registry];
        ConfigurationLayers::validate($graph,$template);
        self::assertEquals((object)['region'=>'west'],Template::view($template,'resolved','31',$graph));
        $registry->{'32'} = new stdClass();
        $parents->{'32'} = '31';
        $this->expectException(Problem::class);
        ConfigurationLayers::validate($graph,$template);
    }
}

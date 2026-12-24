<?php

declare(strict_types=1);

namespace CCS\Tests\Unit;

use CCS\Configuration\Pointer;
use PHPUnit\Framework\TestCase;
use stdClass;

final class ContractTest extends TestCase
{
    public function testComposerAndRuntimeLoadTheCanonicalNamespace(): void
    {
        $root = dirname(__DIR__,2);
        $composer = json_decode(file_get_contents($root.'/composer.json'),true,flags:JSON_THROW_ON_ERROR);
        self::assertSame(['CCS\\'=>'src/'],$composer['autoload']['psr-4']);
        self::assertFalse(class_exists('CCS\\UnavailableFixtureClass'));
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root.'/src',\FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() === 'php') {
                $relative = substr($file->getPathname(),strlen($root.'/src/'),-4);
                $name = 'CCS\\'.str_replace(['/','\\'],'\\',$relative);
                self::assertTrue(class_exists($name),$name);
                self::assertSame($name,(new \ReflectionClass($name))->getName());
            }
        }
    }

    public function testLocalReferencesAndOperationIds(): void
    {
        $api = json_decode(file_get_contents(dirname(__DIR__,2).'/openapi/ccs.json'),flags:JSON_THROW_ON_ERROR);
        self::assertSame('3.1.0',$api->openapi);
        $selection = $api->components->schemas->Get->properties->paths ?? null;
        self::assertInstanceOf(stdClass::class,$selection);
        self::assertSame('array',$selection->type);
        foreach (array_keys((array)$selection) as $keyword) {
            self::assertFalse(str_starts_with($keyword,'/api/'),'An endpoint was nested in the paths selector.');
        }
        $ids = [];
        foreach ($api->paths as $path=>$methods) {
            foreach ($methods as $op) {
                self::assertFalse(isset($ids[$op->operationId]));
                $ids[$op->operationId] = true;
                foreach ($op->parameters ?? [] as $param) {
                    if ($param->in === 'path') {
                        self::assertStringContainsString('{'.$param->name.'}',$path);
                        self::assertTrue($param->required);
                    }
                }
                self::assertNotEmpty((array)$op->responses);
            }
        }
        $nodes = [$api];
        while ($nodes) {
            $node = array_pop($nodes);
            if ($node instanceof stdClass && isset($node->{'$ref'})) {
                self::assertStringStartsWith('#/',$node->{'$ref'});
                self::assertInstanceOf(stdClass::class,Pointer::read($api,substr($node->{'$ref'},1)));
            }
            if (is_object($node) || is_array($node)) {
                array_push($nodes,...array_values((array)$node));
            }
        }
    }
}

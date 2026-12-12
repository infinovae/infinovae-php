<?php

declare(strict_types=1);

namespace Infinovae\Tests;

/**
 * bin/generate on small contracts: what it writes, and what it refuses.
 */
final class GeneratorTest extends \PHPUnit\Framework\TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/infinovae-generator-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        self::remove($this->dir);
    }

    public static function remove(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            assert($file instanceof \SplFileInfo);
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($dir);
    }

    /**
     * @param array<string, array<string, array<string, mixed>>> $paths
     * @param array<string, mixed> $schemas
     * @return array{0: int, 1: string}
     */
    private function generate(array $paths, array $schemas = [], ?string $out = null): array
    {
        $contract = "{$this->dir}/contract.json";
        file_put_contents($contract, json_encode([
            'openapi' => '3.0.3',
            'info' => ['title' => 'Test', 'version' => '9.8.7'],
            'paths' => $paths,
            'components' => ['schemas' => $schemas],
        ], JSON_THROW_ON_ERROR));
        $out ??= "{$this->dir}/out";
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../bin/generate') . ' ' . escapeshellarg($contract) . ' ' . escapeshellarg($out) . ' 2>&1', $output, $status);
        return [$status, implode("\n", $output)];
    }

    /** @return array<string, mixed> */
    private static function op(string $id, string $tag = 'thing'): array
    {
        return ['operationId' => $id, 'tags' => [$tag], 'responses' => ['204' => ['description' => 'Done']]];
    }

    public function testWritesReservedWordsDigitsAndCallableNamespacesAsValidPhp(): void
    {
        [$status, $output] = $this->generate([
            '/things' => ['get' => self::op('thing.list'), 'post' => self::op('thing.new')],
            '/things/print' => ['post' => self::op('thing.print')],
            '/things/clone' => ['post' => self::op('thing.clone')],
            '/things/import' => ['post' => self::op('thing.import')],
            '/things/import/preview' => ['post' => self::op('thing.import.preview')],
            '/things/2044' => ['get' => self::op('thing.results.2044.get')],
            '/things/{this}' => ['delete' => self::op('thing.delete')],
        ]);
        self::assertSame(0, $status, $output);
        self::assertStringContainsString('1 modules, 8 operations, 1 namespaces', $output);
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("{$this->dir}/out", \FilesystemIterator::SKIP_DOTS)) as $file) {
            assert($file instanceof \SplFileInfo);
            exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($file->getPathname()) . ' 2>&1', $lint, $code);
            self::assertSame(0, $code, implode("\n", $lint));
            $files[] = substr($file->getPathname(), strlen("{$this->dir}/out/"));
        }
        sort($files);
        self::assertSame([
            'Facade.php', 'Operations.php', 'Schemas.php', 'Thing/ImportApi.php', 'Thing/Results/_2044Api.php', 'Thing/ResultsApi.php', 'ThingApi.php',
        ], $files);
        $thing = (string) file_get_contents("{$this->dir}/out/ThingApi.php");
        foreach (['list', 'new', 'print', 'clone', 'import', 'delete'] as $method) {
            self::assertStringContainsString("public function {$method}(", $thing);
        }
        self::assertStringContainsString('public readonly \Infinovae\Generated\Thing\ImportApi $import;', $thing);
        self::assertStringContainsString('public function delete(string|int $this_, array $options = []): void', $thing);
        self::assertStringContainsString("['this' => \$this_]", $thing);
        self::assertStringContainsString('public readonly \Infinovae\Generated\Thing\Results\_2044Api $_2044;', (string) file_get_contents("{$this->dir}/out/Thing/ResultsApi.php"));
    }

    public function testRefusesADuplicateOperationId(): void
    {
        [$status, $output] = $this->generate([
            '/a' => ['get' => self::op('thing.get')],
            '/b' => ['get' => self::op('thing.get')],
        ]);
        self::assertSame(1, $status);
        self::assertStringContainsString('duplicate operationId thing.get', $output);
    }

    public function testRefusesANamespaceThatWouldShadowTheClient(): void
    {
        [$status, $output] = $this->generate(['/a' => ['get' => self::op('request.get', 'request')]]);
        self::assertSame(1, $status);
        self::assertStringContainsString('"request" cannot be a namespace of the client', $output);
    }

    public function testRefusesMethodsThatDifferOnlyByCase(): void
    {
        [$status, $output] = $this->generate([
            '/a' => ['get' => self::op('thing.getAll')],
            '/b' => ['get' => self::op('thing.getall')],
        ]);
        self::assertSame(1, $status);
        self::assertStringContainsString('two methods differ only by case', $output);
    }

    public function testRefusesAPagerThatCollides(): void
    {
        $paged = self::op('thing.list');
        $paged['parameters'] = [['in' => 'query', 'name' => 'page', 'schema' => ['type' => 'integer']]];
        $paged['responses'] = ['200' => ['content' => ['application/json' => ['schema' => [
            'type' => 'object',
            'properties' => [
                'data' => ['type' => 'array', 'items' => ['type' => 'string']],
                'meta' => ['type' => 'object', 'properties' => ['total' => ['type' => 'integer'], 'page' => ['type' => 'integer'], 'limit' => ['type' => 'integer']]],
            ],
        ]]]]];
        [$status, $output] = $this->generate(['/a' => ['get' => $paged], '/b' => ['get' => self::op('thing.listAll')]]);
        self::assertSame(1, $status);
        self::assertStringContainsString('its pager "listAll" collides', $output);
    }

    public function testRefusesANamespaceSpanningModulesAndANameWithoutAVerb(): void
    {
        [$status, $output] = $this->generate(['/a' => ['get' => self::op('thing.get', 'one')], '/b' => ['post' => self::op('thing.create', 'two')]]);
        self::assertSame(1, $status);
        self::assertStringContainsString('spans modules one and two', $output);
        [$status, $output] = $this->generate(['/a' => ['get' => self::op('thing')]]);
        self::assertSame(1, $status);
        self::assertStringContainsString('needs a verb', $output);
    }

    public function testRefusesASchemaNamedLikeAType(): void
    {
        $op = self::op('thing.get');
        $op['responses'] = ['200' => ['content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Mixed']]]]];
        [$status, $output] = $this->generate(['/a' => ['get' => $op]], ['Mixed' => ['type' => 'object']]);
        self::assertSame(1, $status);
        self::assertStringContainsString('would collide with a type', $output);
    }

    public function testCutsCyclesBetweenSchemas(): void
    {
        $op = self::op('thing.get');
        $op['responses'] = ['200' => ['content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Node']]]]];
        [$status, $output] = $this->generate(['/a' => ['get' => $op]], [
            'Node' => ['type' => 'object', 'properties' => ['children' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Node']]]],
        ]);
        self::assertSame(0, $status, $output);
        self::assertStringContainsString('@psalm-type Node = array{children?: list<array<string, mixed>>}', (string) file_get_contents("{$this->dir}/out/Schemas.php"));
    }

    public function testRefusesToEmptyADirectoryOfSomethingElse(): void
    {
        $out = "{$this->dir}/precious";
        mkdir($out);
        file_put_contents("{$out}/keep.txt", 'mine');
        [$status, $output] = $this->generate(['/a' => ['get' => self::op('thing.get')]], [], $out);
        self::assertSame(1, $status);
        self::assertStringContainsString('refusing to empty it', $output);
        self::assertFileExists("{$out}/keep.txt");
    }
}

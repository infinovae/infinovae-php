<?php

declare(strict_types=1);

namespace Infinovae\Tests;

use GuzzleHttp\Psr7\Response;
use Infinovae\Client;
use Infinovae\Exception\InvalidArgumentException;
use Infinovae\File;
use Infinovae\Generated\Facade;
use Infinovae\Generated\Operations;
use Infinovae\Pager;

final class FacadeTest extends TestCase
{
    /** The contract next door, when there is one. */
    private static function contractPath(): string
    {
        return getenv('INFINOVAE_CONTRACT') ?: __DIR__ . '/../../infinovae/packages/contracts/openapi.public.json';
    }

    /** An operationId segment as a PHP name, as bin/generate writes it. */
    private static function phpName(string $segment): string
    {
        return preg_match('/^[0-9]/', $segment) ? "_{$segment}" : $segment;
    }

    /**
     * The object holding an operation's method, and the method's name.
     *
     * @return array{0: object, 1: string}
     */
    private static function reach(Client $client, string $id): array
    {
        $segments = array_map(self::phpName(...), explode('.', $id));
        $method = array_pop($segments);
        $node = $client;
        foreach ($segments as $segment) {
            self::assertTrue(isset($node->{$segment}), "{$id}: no {$segment}");
            $node = $node->{$segment};
            self::assertIsObject($node);
        }
        return [$node, $method];
    }

    public function testIsGeneratedFromTheContractOfThisVersion(): void
    {
        self::assertSame(Client::VERSION, Facade::CONTRACT_VERSION);
        self::assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', Client::VERSION);
        $composer = json_decode((string) file_get_contents(__DIR__ . '/../composer.json'), true);
        self::assertIsArray($composer);
        // Packagist takes the version from the tag: none in composer.json.
        self::assertArrayNotHasKey('version', $composer);
    }

    public function testHasTheSameFlagsAsTheClient(): void
    {
        $constants = (new \ReflectionClass(Client::class))->getConstants();
        foreach (['F_JSON', 'F_MULTIPART', 'F_PAGED', 'F_NOT_A_LIST'] as $flag) {
            self::assertSame(constant(Operations::class . "::{$flag}"), $constants[$flag], $flag);
        }
    }

    public function testReachesAndCallsEveryOperationUnderItsRoute(): void
    {
        self::assertGreaterThan(4000, count(Operations::ALL));
        $routes = [];
        foreach (Operations::ALL as $id => [$method, $path, $flags]) {
            $routes["{$method} {$path}"] = $id;

            $this->setUp();
            $client = $this->client();
            [$node, $name] = self::reach($client, $id);
            self::assertTrue(method_exists($node, $name), "{$id}: no method {$name}");
            $reflection = new \ReflectionMethod($node, $name);

            // Arguments: the path parameters in order, then the body or the query, then the options.
            preg_match_all('/\{([^}]+)\}/', $path, $matches);
            $expected = $path;
            $arguments = [];
            foreach ($matches[1] as $i => $parameter) {
                $arguments[] = "v{$i}";
                $expected = str_replace('{' . $parameter . '}', "v{$i}", $expected);
            }
            $parameters = $reflection->getParameters();
            foreach (array_slice($parameters, count($matches[1])) as $parameter) {
                $arguments[] = match ($parameter->getName()) {
                    'body' => [],
                    'query' => [],
                    'options' => $parameter->isOptional() ? [] : ['query' => []],
                    default => self::fail("{$id}: unexpected parameter \${$parameter->getName()}"),
                };
            }
            self::assertSame(count($matches[1]) + (($flags & (Operations::F_JSON | Operations::F_MULTIPART)) ? 2 : (($flags & Operations::F_QUERY) ? 2 : 1)), count($parameters), $id);
            self::assertSame(($flags & (Operations::F_JSON | Operations::F_MULTIPART)) !== 0, $reflection->getParameters()[count($matches[1])]->getName() === 'body', $id);

            $return = (string) $reflection->getReturnType();
            $this->reply(match (true) {
                $return === 'void' => new Response(204),
                str_contains($return, File::class) && !str_contains($return, 'array') => new Response(200, ['content-type' => 'application/octet-stream'], 'x'),
                default => self::json(['data' => []]),
            });
            $node->{$name}(...$arguments);
            $request = $this->lastRequest();
            self::assertSame($method, $request->getMethod(), $id);
            self::assertSame("/api/v1{$expected}", $request->getUri()->getPath(), $id);
            self::assertSame($method === 'POST', $request->hasHeader('idempotency-key'), $id);
        }
        self::assertCount(count(Operations::ALL), $routes, 'two operations share a route');
    }

    public function testPutsAPagerBesideEveryPagedListAndNoneBesideTheOthers(): void
    {
        $client = $this->client();
        $pagers = 0;
        foreach (Operations::ALL as $id => [, , $flags]) {
            [$node, $name] = self::reach($client, $id);
            $pager = "{$name}All";
            if ($flags & Operations::F_PAGED) {
                self::assertSame(0, $flags & Operations::F_NOT_A_LIST, $id);
                self::assertTrue(method_exists($node, $pager), "{$id}: no {$pager}");
                $type = (new \ReflectionMethod($node, $pager))->getReturnType();
                self::assertInstanceOf(\ReflectionNamedType::class, $type);
                self::assertSame(Pager::class, $type->getName());
                $pagers++;
            } else {
                $isOperation = isset(Operations::ALL[substr($id, 0, (int) strrpos($id, '.')) . ".{$pager}"]);
                if (!$isOperation) {
                    self::assertFalse(method_exists($node, $pager), "{$id}: {$pager} beside a list that is not paged");
                }
            }
        }
        self::assertGreaterThan(100, $pagers);
    }

    public function testHasNamespacesThatDoNotShadowTheClient(): void
    {
        $own = [];
        foreach ([Client::class, Facade::class] as $class) {
            $reflection = new \ReflectionClass($class);
            foreach ($reflection->getMethods() as $method) {
                $own[strtolower($method->getName())] = true;
            }
            foreach ($reflection->getProperties() as $property) {
                $own[strtolower($property->getName())] = true;
            }
        }
        self::assertGreaterThan(100, count(Facade::NAMESPACES));
        foreach (array_keys(Facade::NAMESPACES) as $top) {
            self::assertArrayNotHasKey(strtolower($top), $own, $top);
        }
    }

    public function testBuildsANamespaceOnceAndKnowsNoOther(): void
    {
        $client = $this->client();
        self::assertSame($client->invoice, $client->invoice);
        self::assertSame($client->invoice->lines, $client->invoice->lines);
        self::assertTrue(isset($client->invoice));
        self::assertFalse(isset($client->nothing));
        $this->expectException(InvalidArgumentException::class);
        // @phpstan-ignore property.notFound, expr.resultUnused
        $client->nothing;
    }

    public function testCallsAnOperationThatIsAlsoANamespace(): void
    {
        // `invoice.deposits` is an operation, and `invoice.deposits.*` operations too.
        $this->reply(self::json(['data' => []]));
        $client = $this->client();
        self::assertTrue((new \ReflectionClass($client->invoice))->hasMethod('deposits'));
        self::assertTrue((new \ReflectionClass($client->invoice))->hasProperty('deposits'));
        $client->invoice->deposits('inv1', ['version' => 1]);
        self::assertSame('POST', $this->lastRequest()->getMethod());
        self::assertSame('/api/v1/invoices/inv1/deposits', $this->lastRequest()->getUri()->getPath());
    }

    public function testNamesASegmentThatStartsWithADigit(): void
    {
        $this->reply(self::json(['data' => []]));
        $this->client()->realestate->results->_2044->get(['year' => 2026, 'owner' => 'o1']);
        self::assertSame('/api/v1/realestate/results/2044', $this->lastRequest()->getUri()->getPath());
    }

    public function testTakesPhpReservedWordsAsMethodNames(): void
    {
        $reserved = [];
        $words = ['list', 'print', 'clone', 'empty', 'use', 'for', 'try', 'match', 'public', 'default', 'new'];
        foreach (array_keys(Operations::ALL) as $id) {
            foreach (explode('.', $id) as $segment) {
                if (in_array($segment, $words, true)) {
                    $reserved[$segment][] = $id;
                }
            }
        }
        self::assertArrayHasKey('list', $reserved);
        self::assertArrayHasKey('print', $reserved);
        self::assertArrayHasKey('clone', $reserved);
        // Each was called in testReachesAndCallsEveryOperationUnderItsRoute; here, by its plain name.
        $this->reply(self::json(['data' => []]));
        $this->client()->invoice->list();
        self::assertSame('/api/v1/invoices', $this->lastRequest()->getUri()->getPath());
    }

    public function testMatchesThePublicContract(): void
    {
        $path = self::contractPath();
        if (!is_file($path)) {
            self::markTestSkipped("no contract at {$path}");
        }
        $document = self::contract($path);
        $published = [];
        foreach ($document['paths'] as $route => $item) {
            foreach ($item as $method => $operation) {
                if (isset($operation['operationId'])) {
                    $published[$operation['operationId']] = strtoupper($method) . " {$route}";
                }
            }
        }
        $generated = array_map(fn (array $row) => "{$row[0]} {$row[1]}", Operations::ALL);
        if ($document['info']['version'] === Facade::CONTRACT_VERSION) {
            ksort($published);
            self::assertSame($published, $generated);
        } else {
            // A newer contract: nothing generated may have disappeared or moved.
            foreach ($generated as $id => $route) {
                self::assertSame($route, $published[$id] ?? null, $id);
            }
        }
    }

    public function testIsTheGeneratorsOutputUnchanged(): void
    {
        $path = self::contractPath();
        if (!is_file($path)) {
            self::markTestSkipped("no contract at {$path}");
        }
        $document = self::contract($path);
        if ($document['info']['version'] !== Facade::CONTRACT_VERSION) {
            self::markTestSkipped("the contract next door is {$document['info']['version']}, the code {$this->version()}");
        }
        $out = sys_get_temp_dir() . '/infinovae-generated-' . bin2hex(random_bytes(4));
        try {
            exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../bin/generate') . ' ' . escapeshellarg($path) . ' ' . escapeshellarg($out) . ' 2>&1', $output, $status);
            self::assertSame(0, $status, implode("\n", $output));
            $committed = self::tree(__DIR__ . '/../src/Generated');
            $fresh = self::tree($out);
            self::assertSame(array_keys($committed), array_keys($fresh), 'files added or removed: run composer generate');
            foreach ($committed as $file => $hash) {
                self::assertSame($hash, $fresh[$file], "{$file} differs: run composer generate, never edit by hand");
            }
        } finally {
            GeneratorTest::remove($out);
        }
    }

    /**
     * The contract's version and routes.
     *
     * @return array{info: array{version: string}, paths: array<string, array<string, array{operationId?: string}>>}
     */
    private static function contract(string $path): array
    {
        $document = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($document);
        self::assertIsArray($document['info'] ?? null);
        self::assertIsString($document['info']['version'] ?? null);
        self::assertIsArray($document['paths'] ?? null);
        $paths = [];
        foreach ($document['paths'] as $route => $item) {
            self::assertIsArray($item);
            foreach ($item as $method => $operation) {
                $paths[(string) $route][(string) $method] = is_array($operation) && is_string($operation['operationId'] ?? null)
                    ? ['operationId' => $operation['operationId']]
                    : [];
            }
        }
        return ['info' => ['version' => $document['info']['version']], 'paths' => $paths];
    }

    private function version(): string
    {
        return Facade::CONTRACT_VERSION;
    }

    /** @return array<string, string> Relative path => hash. */
    private static function tree(string $dir): array
    {
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
            assert($file instanceof \SplFileInfo);
            $files[substr($file->getPathname(), strlen($dir) + 1)] = (string) hash_file('sha256', $file->getPathname());
        }
        ksort($files);
        return $files;
    }
}

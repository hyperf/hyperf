<?php

declare(strict_types=1);
/**
 * This file is part of Hyperf.
 *
 * @link     https://www.hyperf.io
 * @document https://hyperf.wiki
 * @contact  group@hyperf.io
 * @license  https://github.com/hyperf/hyperf/blob/master/LICENSE
 */

namespace Hyperf\Di\Aop;

use Hyperf\Support\Composer;
use PhpParser\Node;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\NodeTraverser;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;
use PhpParser\PrettyPrinterAbstract;

class Ast
{
    private Parser $astParser;

    private PrettyPrinterAbstract $printer;

    private LineMapPrinter $lineMapPrinter;

    public function __construct()
    {
        $parserFactory = new ParserFactory();
        $this->astParser = $parserFactory->createForNewestSupportedVersion();
        $this->printer = new Standard();
        $this->lineMapPrinter = new LineMapPrinter();
    }

    public function parse(string $code): ?array
    {
        return $this->astParser->parse($code);
    }

    public function proxy(string $className)
    {
        return $this->printer->prettyPrintFile($this->traverseProxyStmts($className));
    }

    /**
     * Generate proxy code together with its line map in a single AST pass.
     *
     * @return array{code: string, map: array{file: string, ranges: array<int, array{int, int, int, int}>}}
     */
    public function proxyWithLineMap(string $className): array
    {
        $result = $this->lineMapPrinter->printWithLineMap($this->traverseProxyStmts($className));
        $file = Composer::getLoader()->findFile($className);
        $originFile = is_string($file) ? (realpath($file) ?: $file) : '';

        return [
            'code' => $result['code'],
            'map' => [
                'file' => $originFile,
                'ranges' => $result['ranges'],
            ],
        ];
    }

    public function parseClassByStmts(array $stmts): string
    {
        $namespace = $className = '';
        foreach ($stmts as $stmt) {
            if ($stmt instanceof Namespace_ && $stmt->name) {
                $namespace = $stmt->name->toString();
                foreach ($stmt->stmts as $node) {
                    if (($node instanceof ClassLike) && $node->name) {
                        $className = $node->name->toString();
                        break;
                    }
                }
            }
        }
        return ($namespace && $className) ? $namespace . '\\' . $className : '';
    }

    /**
     * @return Node[]
     */
    private function traverseProxyStmts(string $className): array
    {
        $code = $this->getCodeByClassName($className);
        $stmts = $this->astParser->parse($code) ?? [];
        $traverser = new NodeTraverser();
        $visitorMetadata = new VisitorMetadata($className);
        // User could modify or replace the node visitors by Hyperf\Di\Aop\AstVisitorRegistry.
        $queue = clone AstVisitorRegistry::getQueue();
        foreach ($queue as $string) {
            $visitor = new $string($visitorMetadata);
            $traverser->addVisitor($visitor);
        }
        return $traverser->traverse($stmts);
    }

    private function getCodeByClassName(string $className): string
    {
        $file = Composer::getLoader()->findFile($className);
        if (! $file) {
            return '';
        }
        return file_get_contents($file);
    }
}

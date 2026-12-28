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

use PhpParser\Node;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\MatchArm;
use PhpParser\Node\PropertyHook;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\ClassConst;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Declare_;
use PhpParser\Node\Stmt\EnumCase;
use PhpParser\Node\Stmt\GroupUse;
use PhpParser\Node\Stmt\InlineHTML;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\Node\Stmt\Nop;
use PhpParser\Node\Stmt\Property;
use PhpParser\Node\Stmt\TraitUse;
use PhpParser\Node\Stmt\Use_;
use PhpParser\PrettyPrinter\Standard;

/**
 * Single-pass pretty printer that tracks the mapping between generated proxy
 * line numbers and original AST node line numbers while printing.
 */
class LineMapPrinter extends Standard
{
    private string $marker = '';

    private bool $tracking = false;

    /**
     * Pretty print the AST file and return both the generated code and
     * compact disjoint line ranges `[proxyStart, proxyEnd, originStart, originEnd]`.
     *
     * @param Node[] $stmts
     * @return array{code: string, ranges: array<int, array{int, int, int, int}>}
     */
    public function printWithLineMap(array $stmts): array
    {
        $this->marker = "\x01LM" . bin2hex(random_bytes(4)) . ':';
        $this->tracking = true;
        try {
            $raw = $this->prettyPrintFile($stmts);
        } finally {
            $this->tracking = false;
        }

        $pattern = '/' . preg_quote($this->marker, '/') . "(H:\\d+|S:\\d+:\\d+|E)\x02/";
        if (! preg_match_all($pattern, $raw, $matches, PREG_OFFSET_CAPTURE)) {
            return ['code' => $raw, 'ranges' => []];
        }

        $line = 1;
        $offset = 0;
        $code = '';
        $stack = [];
        $rawRanges = [];

        foreach ($matches[0] as $index => [$full, $pos]) {
            $chunk = substr($raw, $offset, $pos - $offset);
            $code .= $chunk;
            $line += substr_count($chunk, "\n");
            $offset = $pos + strlen($full);

            $tag = $matches[1][$index][0];
            if ($tag[0] === 'H') {
                $originLine = (int) substr($tag, 2);
                $rawRanges[] = [$line, $line, $originLine, $originLine];
            } elseif ($tag[0] === 'S') {
                [, $originStart, $originEnd] = explode(':', $tag);
                $stack[] = [$line, (int) $originStart, (int) $originEnd];
            } elseif ($stack !== []) {
                [$proxyStart, $originStart, $originEnd] = array_pop($stack);
                $rawRanges[] = [$proxyStart, $line, $originStart, $originEnd];
            }
        }
        $code .= substr($raw, $offset);

        return [
            'code' => $code,
            'ranges' => $this->compressRanges($rawRanges),
        ];
    }

    protected function p(
        Node $node,
        int $precedence = self::MAX_PRECEDENCE,
        int $lhsPrecedence = self::MAX_PRECEDENCE,
        bool $parentFormatPreserved = false
    ): string {
        $code = parent::p($node, $precedence, $lhsPrecedence, $parentFormatPreserved);
        if (! $this->tracking || ! $this->shouldTrackNode($node)) {
            return $code;
        }

        $originStart = $node->getStartLine();
        $originEnd = $node->getEndLine();
        if ($originStart <= 0 || $originEnd <= 0) {
            return $code;
        }

        return $this->marker . 'S:' . $originStart . ':' . $originEnd . "\x02"
            . $code
            . $this->marker . "E\x02";
    }

    protected function pStmt_ClassMethod(ClassMethod $node): string
    {
        $code = parent::pStmt_ClassMethod($node);
        if (! $this->tracking) {
            return $code;
        }

        $headerLine = $node->name->getStartLine();
        if ($headerLine <= 0) {
            $headerLine = $node->getStartLine();
        }
        if ($headerLine <= 0) {
            return $code;
        }

        $tag = $this->marker . 'H:' . $headerLine . "\x02";
        $attrPrefix = $this->pAttrGroups($node->attrGroups);
        if ($attrPrefix !== '' && str_starts_with($code, $attrPrefix)) {
            return $attrPrefix . $tag . substr($code, strlen($attrPrefix));
        }
        return $tag . $code;
    }

    private function shouldTrackNode(Node $node): bool
    {
        if ($node instanceof ArrowFunction || $node instanceof MatchArm || $node instanceof PropertyHook) {
            return true;
        }
        if (! $node instanceof Stmt) {
            return false;
        }

        return ! (
            $node instanceof Namespace_
            || $node instanceof ClassLike
            || $node instanceof ClassMethod
            || $node instanceof Declare_
            || $node instanceof Use_
            || $node instanceof GroupUse
            || $node instanceof TraitUse
            || $node instanceof Property
            || $node instanceof ClassConst
            || $node instanceof EnumCase
            || $node instanceof Nop
            || $node instanceof InlineHTML
        );
    }

    /**
     * Resolve overlapping AST ranges to the narrowest range per proxy line,
     * then merge consecutive lines into compact disjoint ranges.
     *
     * @param array<int, array{int, int, int, int}> $rawRanges
     * @return array<int, array{int, int, int, int}>
     */
    private function compressRanges(array $rawRanges): array
    {
        $lineMap = [];
        $lineWidth = [];
        foreach ($rawRanges as [$proxyStart, $proxyEnd, $originStart, $originEnd]) {
            $width = $proxyEnd - $proxyStart;
            for ($proxyLine = $proxyStart; $proxyLine <= $proxyEnd; ++$proxyLine) {
                if (! isset($lineWidth[$proxyLine]) || $width < $lineWidth[$proxyLine]) {
                    $lineWidth[$proxyLine] = $width;
                    $lineMap[$proxyLine] = min($originEnd, $originStart + ($proxyLine - $proxyStart));
                }
            }
        }

        ksort($lineMap);

        $ranges = [];
        foreach ($lineMap as $proxyLine => $originLine) {
            $lastIndex = count($ranges) - 1;
            if ($lastIndex >= 0) {
                [$ps, $pe, $os, $oe] = $ranges[$lastIndex];
                if ($proxyLine === $pe + 1) {
                    if ($os === $oe && $originLine === $os) {
                        $ranges[$lastIndex][1] = $proxyLine;
                        continue;
                    }
                    if (($pe - $ps) === ($oe - $os) && $originLine === $oe + 1) {
                        $ranges[$lastIndex][1] = $proxyLine;
                        $ranges[$lastIndex][3] = $originLine;
                        continue;
                    }
                }
            }
            $ranges[] = [$proxyLine, $proxyLine, $originLine, $originLine];
        }

        return $ranges;
    }
}

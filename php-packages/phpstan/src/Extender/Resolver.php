<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\PHPStan\Extender;

use Flarum\PHPStan\Extender\MethodCall as ExtenderMethodCall;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Declare_;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\Node\Stmt\Return_;
use PHPStan\Parser\Parser;
use PHPStan\Parser\ParserErrorsException;

class Resolver
{
    private const array CONDITIONAL_EXTENDER_ARGUMENTS = [
        'when' => 1,
        'whenExtensionDisabled' => 1,
        'whenExtensionEnabled' => 1,
        'whenSetting' => 2,
    ];

    /** @var Extender[] */
    private $cachedExtenders = [];
    /** @var FilesProvider */
    private $extenderFilesProvider;
    /** @var Parser */
    private $parser;

    public function __construct(FilesProvider $extenderFilesProvider, Parser $parser)
    {
        $this->extenderFilesProvider = $extenderFilesProvider;
        $this->parser = $parser;
    }

    public function getExtenders(): array
    {
        if ($this->cachedExtenders) {
            return $this->cachedExtenders;
        }

        return $this->cachedExtenders = $this->resolveExtenders();
    }

    public function getExtendersFor(string $extenderClass, ...$args): array
    {
        $extenders = [];

        foreach ($this->getExtenders() as $extender) {
            if ($extender->isExtender($extenderClass)) {
                $extenders[] = $extender;
            }
        }

        return $extenders;
    }

    private function resolveExtenders(): array
    {
        $extenders = [];

        foreach ($this->extenderFilesProvider->getExtenderFiles() as $extenderFile) {
            $extenders = array_merge($extenders, $this->resolveExtendersFromFile($extenderFile));
        }

        return $extenders;
    }

    /**
     * Retrieves all extenders from a given `extend.php` file.
     *
     * @return Extender[]
     * @throws ParserErrorsException
     */
    private function resolveExtendersFromFile($extenderFile): array
    {
        [$extenders] = $this->resolveExtendersFromStatements($this->parser->parseFile($extenderFile));

        return $extenders;
    }

    /**
     * @param Stmt[] $statements
     * @return array{Extender[], bool}
     */
    private function resolveExtendersFromStatements(array $statements): array
    {
        /** @var Extender[] $extenders */
        $extenders = [];

        foreach ($statements as $statement) {
            if ($statement instanceof Namespace_) {
                [$nestedExtenders, $returned] = $this->resolveExtendersFromStatements($statement->stmts);
                $extenders = array_merge($extenders, $nestedExtenders);

                if ($returned) {
                    return [$extenders, true];
                }

                continue;
            }

            if ($statement instanceof Declare_ && $statement->stmts !== null) {
                [$nestedExtenders, $returned] = $this->resolveExtendersFromStatements($statement->stmts);
                $extenders = array_merge($extenders, $nestedExtenders);

                if ($returned) {
                    return [$extenders, true];
                }

                continue;
            }

            if ($statement instanceof Return_) {
                $expression = $statement->expr;

                if ($expression instanceof Array_) {
                    $extenders = array_merge($extenders, $this->resolveExtendersFromArray($expression));
                }

                return [$extenders, true];
            }
        }

        return [$extenders, false];
    }

    /**
     * @return Extender[]
     */
    private function resolveExtendersFromArray(Array_ $array): array
    {
        $extenders = [];

        foreach ($array->items as $item) {
            if (! $item?->value instanceof MethodCall) {
                continue;
            }

            $extender = $this->resolveExtender($item->value);

            if ($extender === null) {
                continue;
            }

            if ($extender->isExtender('Conditional')) {
                $extenders = array_merge($extenders, $this->resolveConditionalExtenders($item->value));
            } else {
                $extenders[] = $extender;
            }
        }

        return $extenders;
    }

    /**
     * @return Extender[]
     */
    private function resolveConditionalExtenders(MethodCall $methodCall): array
    {
        $extenders = [];

        do {
            $methodName = $methodCall->name instanceof Identifier ? $methodCall->name->toString() : null;
            $argumentIndex = $methodName !== null ? (self::CONDITIONAL_EXTENDER_ARGUMENTS[$methodName] ?? null) : null;

            if ($argumentIndex !== null) {
                $expression = $methodCall->args[$argumentIndex]->value ?? null;
                $array = $this->resolveConditionalExtenderArray($expression);

                if ($array !== null) {
                    $extenders = array_merge($extenders, $this->resolveExtendersFromArray($array));
                }
            }

            $methodCall = $methodCall->var instanceof MethodCall ? $methodCall->var : null;
        } while ($methodCall !== null);

        return $extenders;
    }

    private function resolveConditionalExtenderArray(?Expr $expression): ?Array_
    {
        if ($expression instanceof Array_) {
            return $expression;
        }

        if ($expression instanceof ArrowFunction) {
            return $expression->expr instanceof Array_ ? $expression->expr : null;
        }

        if ($expression instanceof Closure) {
            foreach ($expression->stmts as $statement) {
                if ($statement instanceof Return_) {
                    return $statement->expr instanceof Array_ ? $statement->expr : null;
                }
            }
        }

        return null;
    }

    private static function copyArgumentValue(Arg $arg): Expr
    {
        // PHPStan can reuse these parser nodes for diagnostics.
        $value = clone $arg->value;
        $value->setAttributes([]);

        return $value;
    }

    private function resolveExtenderNew(New_ $var, array $methodCalls = []): Extender
    {
        return new Extender($var->class->toString(), array_map(self::copyArgumentValue(...), $var->args), $methodCalls);
    }

    private function resolveMethod(MethodCall $var): ExtenderMethodCall
    {
        return new ExtenderMethodCall($var->name->toString(), array_map(self::copyArgumentValue(...), $var->args));
    }

    private function resolveExtender(MethodCall $value): ?Extender
    {
        $methodStack = [];

        while (true) {
            if (! $value->name instanceof Identifier || $value->isFirstClassCallable()) {
                return null;
            }

            $methodStack[] = $this->resolveMethod($value);

            if (! $value->var instanceof MethodCall) {
                break;
            }

            $value = $value->var;
        }

        $methodStack = array_reverse($methodStack);

        if (! $value->var instanceof New_ || ! $value->var->class instanceof Name || $value->var->isFirstClassCallable()) {
            return null;
        }

        return $this->resolveExtenderNew($value->var, $methodStack);
    }
}

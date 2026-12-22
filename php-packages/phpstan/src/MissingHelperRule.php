<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\PHPStan;

use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Node\FunctionCallableNode;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Reports uses of the Laravel helpers that larastan-helpers.php defines for
 * Larastan's own use, which PHPStan would otherwise take to exist in Flarum.
 *
 * Registered once for calls and once for first-class callables (now(...)), which
 * PHPStan passes to rules as a node of their own. A helper named in a string that
 * is used as a callable ('now') isn't reported.
 *
 * @implements Rule<FuncCall|FunctionCallableNode>
 */
class MissingHelperRule implements Rule
{
    public function __construct(
        protected ReflectionProvider $reflectionProvider,
        /** @var class-string<FuncCall|FunctionCallableNode> */
        protected string $nodeType
    ) {
    }

    public function getNodeType(): string
    {
        return $this->nodeType;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $name = $node instanceof FunctionCallableNode ? $node->getName() : $node->name;

        if (! $name instanceof Name || ! $this->reflectionProvider->hasFunction($name, $scope)) {
            return [];
        }

        $function = $this->reflectionProvider->getFunction($name, $scope);

        if (! $this->isLarastanHelper($function->getFileName()) || $scope->isInFunctionExists($function->getName())) {
            return [];
        }

        return [
            RuleErrorBuilder::message("Function {$function->getName()} not found.")
                ->identifier('function.notFound')
                ->build(),
        ];
    }

    protected function isLarastanHelper(?string $file): bool
    {
        return $file !== null && realpath($file) === realpath(__DIR__.'/../larastan-helpers.php');
    }
}

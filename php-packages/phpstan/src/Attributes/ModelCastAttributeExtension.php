<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\PHPStan\Attributes;

use Flarum\PHPStan\Extender\MethodCall;
use Flarum\PHPStan\Extender\Resolver;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PHPStan\PhpDoc\TypeStringResolver;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\PropertiesClassReflectionExtension;
use PHPStan\Reflection\PropertyReflection;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Type\Generic\TemplateTypeHelper;
use PHPStan\Type\MixedType;
use PHPStan\Type\NullType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\StringType;
use PHPStan\Type\TypeCombinator;

class ModelCastAttributeExtension implements PropertiesClassReflectionExtension
{
    /**
     * Laravel's built-in cast names and the PHPDoc types they read as. They are matched before
     * class names, since class lookups ignore case and "datetime" would otherwise find DateTime.
     */
    private const array BUILT_IN_CAST_TYPES = [
        'int' => 'int',
        'integer' => 'int',
        'real' => 'float',
        'float' => 'float',
        'double' => 'float',
        'decimal' => 'numeric-string',
        'string' => 'string',
        'bool' => 'bool',
        'boolean' => 'bool',
        'object' => 'object',
        'array' => 'array',
        'json' => 'array',
        'collection' => '\Illuminate\Support\Collection',
        'encrypted' => 'string',
        'hashed' => 'string',
        'timestamp' => 'int',
        'date' => '\Carbon\Carbon',
        'datetime' => '\Carbon\Carbon',
        'custom_datetime' => '\Carbon\Carbon',
        'immutable_date' => '\Carbon\CarbonImmutable',
        'immutable_datetime' => '\Carbon\CarbonImmutable',
        'immutable_custom_datetime' => '\Carbon\CarbonImmutable',
    ];

    /**
     * Built-in casts that accept more on write than they return on read.
     */
    private const array BUILT_IN_CAST_WRITE_TYPES = [
        'decimal' => 'int|float|numeric-string',
    ];

    /** @var Resolver */
    private $extendersResolver;
    /** @var TypeStringResolver */
    private $typeStringResolver;
    /** @var ReflectionProvider */
    private $reflectionProvider;

    public function __construct(Resolver $extendersResolver, TypeStringResolver $typeStringResolver, ReflectionProvider $reflectionProvider)
    {
        $this->extendersResolver = $extendersResolver;
        $this->typeStringResolver = $typeStringResolver;
        $this->reflectionProvider = $reflectionProvider;
    }

    public function hasProperty(ClassReflection $classReflection, string $propertyName): bool
    {
        return $this->findCastAttributeMethod($classReflection, $propertyName) !== null;
    }

    public function getProperty(ClassReflection $classReflection, string $propertyName): PropertyReflection
    {
        return $this->resolveCastAttributeProperty($this->findCastAttributeMethod($classReflection, $propertyName), $classReflection);
    }

    private function findCastAttributeMethod(ClassReflection $classReflection, string $propertyName): ?MethodCall
    {
        foreach ($this->extendersResolver->getExtenders() as $extender) {
            if (! $extender->isExtender('Model')) {
                continue;
            }

            foreach (array_merge([$classReflection->getName()], $classReflection->getParentClassesNames()) as $className) {
                if ($className === 'Flarum\Database\AbstractModel') {
                    break;
                }

                if ($extender->extends($className)) {
                    if ($methodCalls = $extender->findMethodCalls('cast')) {
                        foreach ($methodCalls as $methodCall) {
                            $attribute = $methodCall->arguments[0] ?? null;

                            if ($attribute instanceof String_ && $attribute->value === $propertyName) {
                                return $methodCall;
                            }
                        }
                    }
                }
            }
        }

        return null;
    }

    private function resolveCastAttributeProperty(MethodCall $methodCall, ClassReflection $classReflection): PropertyReflection
    {
        $cast = $methodCall->arguments[1] ?? null;

        if ($cast instanceof ClassConstFetch && $cast->class instanceof Name && $cast->name instanceof Identifier && strtolower($cast->name->toString()) === 'class') {
            return $this->resolveCastClassProperty($cast->class->toString(), $classReflection);
        }

        if (! $cast instanceof String_) {
            return new AttributeProperty($classReflection, new MixedType());
        }

        // After the colon come arguments: a date format, a caster's constructor arguments, or what encrypted holds.
        [$name, $argument] = array_pad(explode(':', $cast->value, 2), 2, null);
        $builtIn = strtolower($name);

        if ($builtIn === 'encrypted' && $argument !== null) {
            $builtIn = strtolower(explode(':', $argument, 2)[0]);
        }

        if (isset(self::BUILT_IN_CAST_TYPES[$builtIn])) {
            $writable = isset(self::BUILT_IN_CAST_WRITE_TYPES[$builtIn])
                ? $this->typeStringResolver->resolve(self::BUILT_IN_CAST_WRITE_TYPES[$builtIn].'|null')
                : null;

            return new AttributeProperty(
                $classReflection,
                $this->typeStringResolver->resolve(self::BUILT_IN_CAST_TYPES[$builtIn].'|null'),
                $writable
            );
        }

        return $this->resolveCastClassProperty($name, $classReflection);
    }

    private function resolveCastClassProperty(string $className, ClassReflection $classReflection): PropertyReflection
    {
        if (! $this->reflectionProvider->hasClass($className)) {
            return new AttributeProperty($classReflection, new MixedType());
        }

        $castClass = $this->reflectionProvider->getClass($className);

        if ($castClass->isEnum()) {
            $enum = new ObjectType($className);
            // Eloquent also takes a backed enum's value, or a pure enum's case name.
            $accepted = $castClass->getBackedEnumType() ?? new StringType();

            return new AttributeProperty(
                $classReflection,
                TypeCombinator::addNull($enum),
                TypeCombinator::union($enum, $accepted, new NullType())
            );
        }

        // A Castable class picks its caster at runtime in castUsing(), so only a CastsAttributes class can be read here.
        if (! $castClass->implementsInterface(CastsAttributes::class)) {
            return new AttributeProperty($classReflection, new MixedType());
        }

        $readable = $castClass->getNativeMethod('get')->getOnlyVariant()->getReturnType();
        $setParameters = $castClass->getNativeMethod('set')->getOnlyVariant()->getParameters();
        $writable = isset($setParameters[2]) ? $setParameters[2]->getType() : new MixedType();

        // Eloquent calls the caster for null values too, so its declared types are the attribute's.
        return new AttributeProperty(
            $classReflection,
            TemplateTypeHelper::resolveToBounds($readable),
            TemplateTypeHelper::resolveToBounds($writable)
        );
    }
}

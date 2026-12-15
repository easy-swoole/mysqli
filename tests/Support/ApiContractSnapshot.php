<?php

declare(strict_types=1);

namespace EasySwoole\Mysqli\Tests\Support;

/** 由接口兼容性检查和一次性基线生成器共用的反射辅助方法。 */
final class ApiContractSnapshot
{
    /** @return \Generator<string, \ReflectionClass> 遍历全部源码类型，供契约及类型完整性测试使用。 */
    public static function sourceClasses(string $source): \Generator
    {
        $source = realpath($source);
        if ($source === false) { throw new \RuntimeException('API source directory does not exist'); }
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') { continue; }
            $relative = substr($file->getPathname(), strlen($source) + 1, -4);
            $name = 'EasySwoole\\Mysqli\\' . str_replace(DIRECTORY_SEPARATOR, '\\', $relative);
            if (!class_exists($name) && !interface_exists($name) && !trait_exists($name)) {
                throw new \RuntimeException('Cannot reflect source symbol ' . $name);
            }
            yield $name => new \ReflectionClass($name);
        }
    }

    public static function capture(string $source): array
    {
        $classes = [];
        foreach (self::sourceClasses($source) as $name => $class) {
            if (str_contains($class->getDocComment() ?: '', '@internal')) { continue; }
            $methods = [];
            foreach ($class->getMethods(\ReflectionMethod::IS_PUBLIC | \ReflectionMethod::IS_PROTECTED) as $method) {
                if ($method->getDeclaringClass()->getName() !== $name || $method->getFileName() === false) { continue; }
                if (str_contains($method->getDocComment() ?: '', '@internal')) { continue; }
                $parameters = [];
                foreach ($method->getParameters() as $parameter) {
                    $parameters[] = ['name' => $parameter->getName(), 'byReference' => $parameter->isPassedByReference(),
                        'variadic' => $parameter->isVariadic(), 'optional' => $parameter->isOptional(),
                        'hasDefault' => $parameter->isDefaultValueAvailable(),
                        'default' => $parameter->isDefaultValueAvailable() ? self::defaultValue($parameter->getDefaultValue()) : null,
                        'type' => self::type($parameter->getType())];
                }
                $methods[$method->getName()] = ['visibility' => $method->isPublic() ? 'public' : 'protected',
                    'static' => $method->isStatic(), 'final' => $method->isFinal(), 'returnByReference' => $method->returnsReference(),
                    'parameters' => $parameters, 'returnType' => self::type($method->getReturnType())];
            }
            ksort($methods);
            $classes[$name] = ['kind' => $class->isEnum() ? 'enum' : ($class->isInterface() ? 'interface' : ($class->isTrait() ? 'trait' : 'class')),
                'final' => $class->isFinal(), 'abstract' => $class->isAbstract(), 'methods' => $methods];
        }
        ksort($classes);
        return ['format' => 1, 'classes' => $classes];
    }

    /** 联合类型的顺序和可空类型的写法属于展示差异，不代表接口发生变化。 */
    public static function type(?\ReflectionType $type): ?array
    {
        if ($type === null) { return null; }
        if ($type instanceof \ReflectionNamedType) {
            $types = [$type->getName()];
            if ($type->allowsNull() && !in_array($type->getName(), ['mixed', 'null'], true)) { $types[] = 'null'; }
        } elseif ($type instanceof \ReflectionUnionType) {
            $types = [];
            foreach ($type->getTypes() as $part) { array_push($types, ...self::type($part)); }
        } else {
            $parts = array_map(static fn(\ReflectionType $part): string => implode('|', self::type($part)), $type->getTypes());
            sort($parts);
            $types = [implode('&', $parts)];
        }
        $types = array_values(array_unique($types));
        sort($types);
        return $types;
    }

    public static function defaultValue(mixed $value): array
    {
        if ($value instanceof \UnitEnum) { return ['enum' => $value::class, 'case' => $value->name]; }
        if (is_array($value)) {
            $items = [];
            foreach ($value as $key => $item) { $items[] = ['key' => $key, 'value' => self::defaultValue($item)]; }
            return ['type' => 'array', 'items' => $items];
        }
        if ($value === null || is_scalar($value)) { return ['type' => get_debug_type($value), 'value' => $value]; }
        throw new \RuntimeException('Unsupported API default value ' . get_debug_type($value));
    }

    /** 只允许在原先未声明类型的位置补充声明；已有参数的取值范围不能缩小。 */
    public static function keepsExistingType(?array $before, ?array $after, ?string $declaringClass = null): bool
    {
        if ($before === null) { return true; }
        if ($after === null) { return false; }
        if (in_array('mixed', $after, true)) { return true; }
        // 不同 PHP 环境可能将 self 反射为声明类全名。比较时统一两侧，保留 static 的语义。
        if ($declaringClass !== null) {
            $resolve = static fn(string $type): string => $type === 'self' ? $declaringClass : $type;
            $before = array_map($resolve, $before);
            $after = array_map($resolve, $after);
        }
        return array_diff($before, $after) === [];
    }
}

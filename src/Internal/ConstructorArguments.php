<?php

declare(strict_types=1);

namespace Datamoll\Provider\Internal;

use InvalidArgumentException;
use ReflectionClass;
use ReflectionMethod;

/**
 * Maps an options array onto constructor arguments, so PHP 7.4 callers can use
 * the same option names that PHP 8 callers pass as named arguments.
 *
 * Defaults stay in the constructor signature: an omitted option receives the
 * constructor default, and an unknown option is rejected instead of silently
 * ignored.
 *
 * @internal
 */
final class ConstructorArguments
{
    /**
     * @param class-string $class
     * @param array<array-key, mixed> $options
     * @return list<mixed>
     */
    public static function fromArray(string $class, array $options): array
    {
        $parameters = (new ReflectionMethod($class, "__construct"))->getParameters();
        $known = [];
        foreach ($parameters as $parameter) {
            $known[$parameter->getName()] = true;
        }

        foreach (array_keys($options) as $name) {
            if (!is_string($name) || !isset($known[$name])) {
                throw new InvalidArgumentException(sprintf(
                    "Unknown %s option %s. Supported options: %s.",
                    (new ReflectionClass($class))->getShortName(),
                    is_string($name) ? '"' . $name . '"' : "at index " . $name,
                    implode(", ", array_keys($known))
                ));
            }
        }

        $arguments = [];
        foreach ($parameters as $parameter) {
            $name = $parameter->getName();
            if (array_key_exists($name, $options)) {
                $arguments[] = $options[$name];
                continue;
            }

            if (!$parameter->isDefaultValueAvailable()) {
                throw new InvalidArgumentException(sprintf(
                    "Missing required %s option \"%s\".",
                    (new ReflectionClass($class))->getShortName(),
                    $name
                ));
            }

            $arguments[] = $parameter->getDefaultValue();
        }

        return $arguments;
    }
}

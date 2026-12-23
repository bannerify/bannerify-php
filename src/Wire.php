<?php

declare(strict_types=1);

namespace Bannerify;

/**
 * PHP writes an empty array as [], and the API wants {} where it expects an object.
 *
 * @internal
 */
final class Wire
{
    /**
     * $value with each empty array that stands for an object replaced by an empty object.
     * A shape is ['each' => shape] for a list, or ['fields' => [name => shape]] for an object.
     */
    public static function encode(mixed $value, array $shape): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (isset($shape['each'])) {
            return array_map(static fn (mixed $item): mixed => self::encode($item, $shape['each']), $value);
        }
        foreach ($shape['fields'] as $name => $inner) {
            if (isset($value[$name])) {
                $value[$name] = self::encode($value[$name], $inner);
            }
        }

        return $value === [] ? new \stdClass() : $value;
    }
}

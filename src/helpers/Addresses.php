<?php

namespace justinholtweb\corndog\helpers;

/**
 * Email addresses, in and out of the three shapes Yii’s mailer accepts.
 *
 * `setTo()` takes a string, a list of strings, or an `email => name` map, and every message in the
 * wild uses whichever one its author happened to type. Everything inside Corndog works on one
 * shape — a list of `['email' => …, 'name' => …]` — and this is where that conversion lives.
 */
abstract class Addresses
{
    /**
     * @return array<int, array{email: string, name: string|null}>
     */
    public static function normalise(mixed $value): array
    {
        if ($value === null || $value === '' || $value === []) {
            return [];
        }

        if (is_string($value)) {
            return self::fromString($value);
        }

        if (!is_array($value)) {
            return [];
        }

        $addresses = [];

        foreach ($value as $key => $item) {
            // ['a@b.com' => 'Name'] — the map form.
            if (is_string($key) && str_contains($key, '@')) {
                $addresses[] = ['email' => $key, 'name' => is_string($item) && $item !== '' ? $item : null];
                continue;
            }

            // Already normalised, or something close enough to it.
            if (is_array($item) && isset($item['email'])) {
                $addresses[] = ['email' => (string)$item['email'], 'name' => isset($item['name']) ? (string)$item['name'] : null];
                continue;
            }

            if (is_string($item)) {
                $addresses = array_merge($addresses, self::fromString($item));
                continue;
            }

            // Symfony’s own Address objects, which is what a message built by hand can contain.
            if (is_object($item) && method_exists($item, 'getAddress')) {
                $name = method_exists($item, 'getName') ? $item->getName() : null;
                $addresses[] = ['email' => $item->getAddress(), 'name' => $name !== '' ? $name : null];
            }
        }

        return $addresses;
    }

    /**
     * @param array<int, array{email: string, name: string|null}> $addresses
     */
    public static function toString(array $addresses): string
    {
        return implode(', ', array_map(static function(array $address): string {
            return $address['name']
                ? sprintf('%s <%s>', $address['name'], $address['email'])
                : $address['email'];
        }, $addresses));
    }

    /**
     * Just the addresses, for searching and for handing back to the mailer.
     *
     * @param array<int, array{email: string, name: string|null}> $addresses
     * @return string[]
     */
    public static function emails(array $addresses): array
    {
        return array_values(array_filter(array_map(static fn(array $address) => $address['email'], $addresses)));
    }

    /**
     * Everything a mailer can be handed back: `['a@b.com' => 'Name', 'c@d.com']`.
     *
     * @param array<int, array{email: string, name: string|null}> $addresses
     */
    public static function forMailer(array $addresses): array
    {
        $out = [];

        foreach ($addresses as $address) {
            if ($address['name']) {
                $out[$address['email']] = $address['name'];
            } else {
                $out[] = $address['email'];
            }
        }

        return $out;
    }

    /**
     * Split a typed-in list: `"Someone <a@b.com>, c@d.com"`.
     *
     * @return array<int, array{email: string, name: string|null}>
     */
    public static function parseList(string $value): array
    {
        $addresses = [];

        foreach (preg_split('/[,;\n]+/', $value) ?: [] as $part) {
            $addresses = array_merge($addresses, self::fromString($part));
        }

        return $addresses;
    }

    /**
     * @return array<int, array{email: string, name: string|null}>
     */
    private static function fromString(string $value): array
    {
        $value = trim($value);

        if ($value === '') {
            return [];
        }

        if (preg_match('/^(.*?)<([^>]+)>$/', $value, $matches)) {
            $name = trim($matches[1], " \t\"'");

            return [['email' => trim($matches[2]), 'name' => $name !== '' ? $name : null]];
        }

        return [['email' => $value, 'name' => null]];
    }
}

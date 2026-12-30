<?php

declare(strict_types=1);

namespace Sunrice\Admin\Support;

/**
 * What the panel's forms say for a field that is required because a switch
 * is on or off. Laravel's own lines call the switch "accepted" or
 * "declined", which reads as if someone had agreed to it.
 *
 * @internal
 */
final class RuleMessages
{
    /** @return array<string, string> for a validator's messages, in the panel's language */
    public static function all(): array
    {
        return array_map(fn (string $line): string => (string) Say::it($line), [
            'required_if_accepted' => 'The :attribute field is required when ":other" is on.',
            'required_if_declined' => 'The :attribute field is required when ":other" is off.',
        ]);
    }
}

<?php

declare(strict_types=1);

namespace Sunrice\Admin\Ai;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Sunrice\Admin\Panel;
use Sunrice\Admin\Panels;

/**
 * An AI access token. The plain token is shown once when it's created;
 * only its SHA-256 hash is stored. It belongs to the panel it was made in
 * and works only at that panel's endpoint: the panel is part of what is
 * hashed, so at any other the token isn't found.
 *
 * @property int $id
 * @property string $user_id
 * @property string $name
 * @property string $token_hash
 * @property-read string $panel the id of its panel
 * @property bool $read_only
 * @property Carbon|null $expires_at
 * @property Carbon|null $last_used_at
 * @property string|null $last_used_ip
 * @property Carbon|null $created_at
 *
 * @api
 */
class AiToken extends Model
{
    public const PREFIX = 'sra_';

    protected $table = 'sunrice_ai_tokens';

    protected $guarded = [];

    protected $hidden = ['token_hash'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['read_only' => 'boolean', 'expires_at' => 'datetime', 'last_used_at' => 'datetime'];
    }

    /**
     * Tokens from before there was a column for it are the default panel's.
     *
     * @return Attribute<string, string>
     */
    protected function panel(): Attribute
    {
        return Attribute::get(fn (mixed $panel): string => is_string($panel) ? $panel : Panel::DEFAULT);
    }

    /**
     * A new token for a user of the current panel: the record and the plain token (show it once).
     *
     * @return array{0: AiToken, 1: string}
     */
    public static function issue(string $userId, string $name, bool $readOnly = false, ?Carbon $expiresAt = null): array
    {
        $plain = self::PREFIX.Str::random(40);
        $panel = Panels::named()?->getId();
        $token = static::query()->create([
            'user_id' => $userId,
            'name' => Str::limit(trim($name), 100, ''),
            'token_hash' => self::hash($plain, $panel),
            'read_only' => $readOnly,
            'expires_at' => $expiresAt,
            // The default panel's is the column's default: its tokens can be made before `migrate` added it.
            ...$panel === null ? [] : ['panel' => $panel],
        ]);

        return [$token, $plain];
    }

    /** The current panel's token for this plain value, if it exists and hasn't expired. */
    public static function findValid(string $plain): ?self
    {
        $prefixLength = strlen(self::PREFIX);
        if (! str_starts_with($plain, self::PREFIX) || strlen($plain) !== $prefixLength + 40 || ! ctype_alnum(substr($plain, $prefixLength))) {
            return null;
        }
        $panel = Panels::named()?->getId();
        $token = static::query()->where('token_hash', self::hash($plain, $panel))->first();

        return $token !== null && $token->panel === ($panel ?? Panel::DEFAULT) && ($token->expires_at === null || $token->expires_at->isFuture()) ? $token : null;
    }

    /** A named panel's id goes before the token; the default panel's tokens are hashed as they always were. */
    private static function hash(string $plain, ?string $panel): string
    {
        return hash('sha256', $panel === null ? $plain : "{$panel}|{$plain}");
    }
}

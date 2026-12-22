<?php

declare(strict_types=1);

namespace Sunrice\Admin\Actions\Ai;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Sunrice\Admin\Ai\AiToken;
use Sunrice\Admin\Security\SecurityLog;
use Sunrice\Admin\Users\Impersonation;

/**
 * Creates an AI access token for a user: the record and the plain token,
 * to show once. A security event. Refused while impersonating: the token
 * would outlast it.
 *
 * @api
 */
final class CreateAiToken
{
    public function __construct(private SecurityLog $security) {}

    /** @return array{0: AiToken, 1: string} */
    public function handle(Model $user, string $name, bool $readOnly = false, ?Carbon $expiresAt = null): array
    {
        app(Impersonation::class)->refuseCredentialChange();
        $key = $user->getKey();
        [$token, $plain] = AiToken::issue(is_scalar($key) ? (string) $key : '', $name, $readOnly, $expiresAt);
        $this->security->record('token created', $user, null, ['note' => "\"{$token->name}\"".($readOnly ? ', read-only' : '').($expiresAt === null ? '' : ', expires '.$expiresAt->toDateString())]);

        return [$token, $plain];
    }
}

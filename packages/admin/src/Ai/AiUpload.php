<?php

declare(strict_types=1);

namespace Sunrice\Admin\Ai;

use DateTimeZone;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Sunrice\Admin\Actions\Media\SaveMediaFolder;
use Sunrice\Admin\Media\Media;
use Sunrice\Admin\Media\MediaFolder;
use Throwable;

/**
 * An upload link an AI agent asked for (request_upload): only its user
 * may use it, until it expires; the files go into a folder of their own
 * ("AI uploads {date time}", made with the first file) or the one the
 * agent chose, and the agent reads back which arrived.
 *
 * @property int $id
 * @property string $batch
 * @property string $user_id
 * @property string|null $token_name
 * @property int|null $folder_id
 * @property bool $own_folder
 * @property list<int> $media_ids
 * @property Carbon $expires_at
 * @property Carbon|null $created_at
 *
 * @internal
 */
final class AiUpload extends Model
{
    /** How long a link works. */
    public const MINUTES = 60;

    protected $table = 'sunrice_ai_uploads';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['media_ids' => 'array', 'own_folder' => 'boolean', 'expires_at' => 'datetime', 'folder_id' => 'integer'];
    }

    public static function open(string $userId, ?string $tokenName, ?int $folderId): self
    {
        return self::query()->create([
            'batch' => Str::random(40),
            'user_id' => $userId,
            'token_name' => $tokenName === null ? null : Str::limit($tokenName, 100, ''),
            'folder_id' => $folderId,
            'own_folder' => $folderId === null,
            'media_ids' => [],
            'expires_at' => now()->addMinutes(self::MINUTES),
        ]);
    }

    /** A well-formed batch id's link, if it exists. */
    public static function find(string $batch): ?self
    {
        return strlen($batch) === 40 && ctype_alnum($batch) ? self::query()->where('batch', $batch)->first() : null;
    }

    public function expired(): bool
    {
        return $this->expires_at->isPast();
    }

    /**
     * The folder the next file goes into: the agent's, or the link's own,
     * made the first time (one per link, also when files arrive at once).
     */
    public function folder(): ?int
    {
        if (! $this->own_folder) {
            return $this->folder_id !== null && MediaFolder::query()->whereKey($this->folder_id)->exists() ? $this->folder_id : null;
        }

        return DB::transaction(function (): ?int {
            $fresh = self::query()->whereKey($this->id)->lockForUpdate()->firstOrFail();
            if ($fresh->folder_id !== null && MediaFolder::query()->whereKey($fresh->folder_id)->exists()) {
                return $this->folder_id = $fresh->folder_id;
            }
            $base = 'AI uploads '.$this->created_at?->copy()->setTimezone(self::timezone())->format('Y-m-d H:i');
            $folder = null;
            for ($n = 1; $folder === null && $n <= 20; $n++) {
                try {
                    $folder = app(SaveMediaFolder::class)->handle($n === 1 ? $base : "{$base} ({$n})");
                } catch (ValidationException) {
                    // A folder with this name exists already: number it.
                }
            }
            $fresh->forceFill(['folder_id' => $folder?->id])->save();

            return $this->folder_id = $folder?->id;
        });
    }

    /** Notes a file that arrived through the link. */
    public function add(Media $media): void
    {
        DB::transaction(function () use ($media): void {
            $fresh = self::query()->whereKey($this->id)->lockForUpdate()->firstOrFail();
            $fresh->forceFill(['media_ids' => [...$fresh->media_ids, $media->id]])->save();
            $this->media_ids = $fresh->media_ids;
        });
    }

    /**
     * The files that arrived and are still in the library (not in the trash), oldest first.
     *
     * @return Collection<int, Media>
     */
    public function files(): Collection
    {
        return Media::query()->whereKey($this->media_ids)->orderBy('id')->get();
    }

    /** The store's time zone for names: sunrice-admin.timezone, else the app's. */
    public static function timezone(): DateTimeZone
    {
        $zone = config('sunrice-admin.timezone');
        $app = config('app.timezone');
        try {
            return new DateTimeZone(is_string($zone) && $zone !== '' ? $zone : (is_string($app) && $app !== '' ? $app : 'UTC'));
        } catch (Throwable) {
            return new DateTimeZone('UTC');
        }
    }
}

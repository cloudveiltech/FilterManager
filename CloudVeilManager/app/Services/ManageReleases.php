<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Asks the Releases section of Manage which versions to offer.
 *
 * Null always means "Manage has no say in this", and the caller carries on with
 * the system_versions table and public/releases as it did before.
 */
class ManageReleases
{
    /** How long to leave Manage alone after it fails to answer. */
    private const RETRY_SECONDS = 60;

    /** How long an old answer may stand in while Manage is unreachable. */
    private const LAST_ANSWER_DAYS = 30;

    /**
     * Everything Manage offers for a platform name such as cv4w-x64.
     *
     * @return array{app: string, channels: array<string, array<string, mixed>|null>, halted: array<int, string>}|null
     */
    public function feed(string $platform): ?array
    {
        return $this->ask('feeds', $platform);
    }

    /**
     * What Manage offers in one channel: Alpha, Beta or Stable.
     *
     * @return array<string, mixed>|null
     */
    public function offered(string $platform, string $channel): ?array
    {
        return $this->feed($platform)['channels'][$channel] ?? null;
    }

    public function isHalted(string $platform, ?string $version): bool
    {
        return in_array($version, $this->feed($platform)['halted'] ?? [], true);
    }

    /**
     * Where an installer is, by its exact name. The url is null when it was halted.
     *
     * @return array{status: string, url: string|null}|null
     */
    public function file(string $fileName): ?array
    {
        return $this->ask('files', $fileName);
    }

    /**
     * Manage's answer, from the cache while it is fresh. If Manage cannot be
     * reached the last answer stands: dropping to the old records instead could
     * offer a version that has since been halted.
     */
    private function ask(string $kind, string $name): ?array
    {
        $baseUrl = rtrim((string) config('services.manage.url'), '/');

        // Names come from the address a device asked for, so nothing odd gets passed on.
        if ($baseUrl === '' || preg_match('/^[A-Za-z0-9][A-Za-z0-9._+-]{0,189}$/', $name) !== 1) {
            return null;
        }

        $key = "manage_releases:{$kind}:{$name}";
        $cached = Cache::get($key);

        if ($cached !== null) {
            return $cached['answer'];
        }

        try {
            $response = Http::acceptJson()
                ->connectTimeout(2)
                ->timeout(4)
                ->get("{$baseUrl}/api/v1/releases/{$kind}/" . rawurlencode($name));

            if ($response->notFound()) {
                Cache::forget("{$key}:last");
                Cache::put($key, ['answer' => null], $this->cacheSeconds());
                return null;
            }

            $answer = $response->throw()->json();

            if (!is_array($answer)) {
                throw new \UnexpectedValueException('The answer was not JSON.');
            }
        } catch (Throwable $e) {
            Log::warning("Could not ask Manage about {$kind} {$name}: " . $e->getMessage());

            $answer = Cache::get("{$key}:last");
            Cache::put($key, ['answer' => $answer], self::RETRY_SECONDS);
            return $answer;
        }

        Cache::put("{$key}:last", $answer, now()->addDays(self::LAST_ANSWER_DAYS));
        Cache::put($key, ['answer' => $answer], $this->cacheSeconds());

        return $answer;
    }

    private function cacheSeconds(): int
    {
        return (int) config('services.manage.releases_cache_seconds', 60);
    }
}

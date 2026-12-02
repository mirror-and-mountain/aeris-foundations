<?php

namespace MM\Aeris\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class WorkerReleases
{
    private const KEY = 'aeris.worker-tags.v1';

    /**
     * Read cached release discovery without any network work on the worker list.
     *
     * @return array{tags: list<string>, error: ?string, checked_at: ?string}
     */
    public function cached(): array
    {
        return Cache::get(self::KEY, ['tags' => [], 'error' => null, 'checked_at' => null]);
    }

    /**
     * Query only the fixed GitHub repository, with bounded pagination and deadlines.
     *
     * @return array{tags: list<string>, error: ?string, checked_at: ?string}
     */
    public function tags(): array
    {
        if (Cache::has(self::KEY)) {
            return $this->cached();
        }
        $tags = [];
        $error = null;
        $ttl = 600;
        try {
            for ($page = 1; $page <= 3; $page++) {
                $response = Http::acceptJson()->withHeaders(['User-Agent' => 'Aeris-Portal'])
                    ->withOptions(['verify' => true])->withoutRedirecting()->connectTimeout(1)->timeout(3)
                    ->get('https://api.github.com/repos/mirror-and-mountain/aeris-worker/tags', ['per_page' => 100, 'page' => $page]);
                if (! $response->successful()) {
                    $error = in_array($response->status(), [403, 429], true)
                        ? 'GitHub rate limit or access restriction; retry after the discovery cache expires.'
                        : 'GitHub tag discovery unavailable (HTTP '.$response->status().').';
                    $ttl = in_array($response->status(), [403, 429], true) ? 600 : 60;
                    if (in_array($response->status(), [403, 429], true)) {
                        $retry = $response->header('Retry-After');
                        $reset = $response->header('X-RateLimit-Reset');
                        if (is_string($retry) && ctype_digit($retry)) {
                            $ttl = max(60, min(3600, (int) $retry));
                        } elseif (is_string($reset) && ctype_digit($reset)) {
                            $ttl = max(60, min(3600, (int) $reset - now()->timestamp));
                        }
                    }
                    break;
                }
                $data = $response->json();
                if (! is_array($data) || ! array_is_list($data) || count($data) > 100) {
                    $error = 'GitHub returned an invalid tag list.';
                    $ttl = 60;
                    break;
                }
                foreach ($data as $tag) {
                    if (is_array($tag) && is_string($tag['name'] ?? null) && WorkerVersion::valid($tag['name'])) {
                        $tags[] = $tag['name'];
                    }
                }
                if (count($data) < 100) {
                    break;
                }
                if ($page === 3) {
                    $error = 'Tag discovery is limited to 300 tags; a newer release may exist beyond this snapshot.';
                }
            }
        } catch (ConnectionException) {
            $error = 'GitHub could not be reached securely; check outbound HTTPS and system CA trust.';
            $ttl = 60;
        }
        $tags = array_values(array_unique($tags));
        usort($tags, fn (string $a, string $b): int => WorkerVersion::compare($b, $a));
        $result = ['tags' => $tags, 'error' => $error, 'checked_at' => now()->toIso8601String()];
        Cache::put(self::KEY, $result, $ttl);

        return $result;
    }

    /**
     * Select only newer tags appropriate for the installed channel.
     *
     * @param  array<string>  $tags  Discovered valid tags.
     * @param  string|null  $installed  Observed running version, not bundle metadata.
     * @return list<string>
     */
    public function upgrades(array $tags, ?string $installed): array
    {
        return $installed === null ? [] : array_values(array_filter($tags, fn (string $tag): bool => WorkerVersion::upgrade($tag, $installed)));
    }
}

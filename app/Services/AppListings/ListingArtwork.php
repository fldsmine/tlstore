<?php

declare(strict_types=1);

namespace App\Services\AppListings;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;

/**
 * Resolves artwork from the official store listing first, uses agent-supplied
 * links only as a fallback, then files it on the configured public disk.
 */
class ListingArtwork
{
    /**
     * @param  array<int, string>  $screenshotUrls
     * @return array{icon: string, screenshots: array<int, string>}
     */
    public function store(
        string $slug,
        string $store,
        string $storeLink,
        string $fallbackIconUrl,
        array $fallbackScreenshotUrls,
    ): array
    {
        $disk = $this->disk();
        $official = $this->officialStoreAssets($store, $storeLink);

        $icon = $this->fetchFirst(array_filter([
            $official['icon'] ?? null,
            $fallbackIconUrl,
        ]));
        if ($icon === null) {
            throw new RuntimeException('Could not download the app icon from its official store listing.');
        }

        $minimumScreenshots = (int) config('ai-listings.image.min_screenshots', 2);
        $maximumScreenshots = (int) config('ai-listings.image.max_screenshots', 4);
        $screenshotUrls = array_values(array_unique(array_filter([
            ...($official['screenshots'] ?? []),
            ...$fallbackScreenshotUrls,
        ], static fn ($url): bool => is_string($url) && preg_match('#^https?://#i', $url) === 1)));
        $screenshots = [];
        $lastScreenshotError = null;

        foreach ($screenshotUrls as $url) {
            if (count($screenshots) >= $maximumScreenshots) break;
            try {
                $screenshots[] = $this->fetch($url);
            } catch (\Throwable $error) {
                $lastScreenshotError = $error;
            }
        }

        if (count($screenshots) < $minimumScreenshots) {
            throw new RuntimeException(
                'The official store page and agent links did not provide '.$minimumScreenshots.' downloadable screenshots.'
                .($lastScreenshotError ? ' '.$lastScreenshotError->getMessage() : '')
            );
        }

        $iconPath = 'app-icons/'.$slug.'.'.$icon['extension'];
        $this->write($disk, $iconPath, $icon['body']);

        $storedScreenshots = [];
        foreach ($screenshots as $index => $shot) {
            $path = 'app-screenshots/'.$slug.'/'.($index + 1).'.'.$shot['extension'];
            $this->write($disk, $path, $shot['body']);
            $storedScreenshots[] = $path;
        }

        return ['icon' => $iconPath, 'screenshots' => $storedScreenshots];
    }

    public function diskName(): string
    {
        return (string) config('ai-listings.disk', 'web');
    }

    private function disk(): Filesystem
    {
        try {
            return Storage::disk($this->diskName());
        } catch (InvalidArgumentException $error) {
            throw new RuntimeException(
                'The ['.$this->diskName().'] disk is not configured. Add it to config/filesystems.php '
                .'or set AI_LISTINGS_DISK to a disk you already have. Original error: '.$error->getMessage()
            );
        }
    }

    /** @return array{icon?: string, screenshots?: array<int, string>} */
    private function officialStoreAssets(string $store, string $storeLink): array
    {
        return match ($store) {
            'Google Play' => $this->googlePlayAssets($storeLink),
            'Apple App Store' => $this->appleStoreAssets($storeLink),
            'Samsung Galaxy Store' => $this->samsungStoreAssets($storeLink),
            default => [],
        };
    }

    /** @return array{icon?: string, screenshots?: array<int, string>} */
    private function googlePlayAssets(string $storeLink): array
    {
        $response = Http::withHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; TrustLensListingBot/1.0)'])
            ->timeout((int) config('ai-listings.image.timeout', 30))
            ->get($this->withQuery($storeLink, ['hl' => 'en']));
        if ($response->failed()) return [];

        $document = $this->document($response->body());
        if (! $document) return [];

        $icon = null;
        foreach ($document->getElementsByTagName('meta') as $meta) {
            if (strtolower($meta->getAttribute('property')) === 'og:image') {
                $icon = trim($meta->getAttribute('content'));
                break;
            }
        }

        $screenshots = [];
        foreach ($document->getElementsByTagName('img') as $image) {
            if (preg_match('/^screenshot\s+\d+/i', trim($image->getAttribute('alt'))) !== 1) continue;
            $url = trim($image->getAttribute('src'));
            if (str_starts_with($url, 'https://')) $screenshots[] = $url;
        }

        return ['icon' => $icon, 'screenshots' => array_values(array_unique($screenshots))];
    }

    /** @return array{icon?: string, screenshots?: array<int, string>} */
    private function appleStoreAssets(string $storeLink): array
    {
        $path = (string) parse_url($storeLink, PHP_URL_PATH);
        if (preg_match('#/id(\d+)#', $path, $matches) !== 1) return [];
        $parts = explode('/', trim($path, '/'));
        $country = count($parts) > 0 && preg_match('/^[a-z]{2}$/i', $parts[0]) ? strtolower($parts[0]) : 'us';
        $response = Http::acceptJson()->timeout((int) config('ai-listings.image.timeout', 30))
            ->get('https://itunes.apple.com/lookup', ['id' => $matches[1], 'country' => $country]);
        if ($response->failed()) return [];

        $listing = $response->json('results.0');
        if (! is_array($listing)) return [];

        return [
            'icon' => $listing['artworkUrl512'] ?? $listing['artworkUrl100'] ?? null,
            'screenshots' => array_values(array_filter(
                array_merge((array) ($listing['screenshotUrls'] ?? []), (array) ($listing['ipadScreenshotUrls'] ?? [])),
                static fn ($url): bool => is_string($url) && str_starts_with($url, 'https://'),
            )),
        ];
    }

    /** @return array{icon?: string, screenshots?: array<int, string>} */
    private function samsungStoreAssets(string $storeLink): array
    {
        $response = Http::withHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; TrustLensListingBot/1.0)'])
            ->timeout((int) config('ai-listings.image.timeout', 30))
            ->get($storeLink);
        if ($response->failed()) return [];

        $document = $this->document($response->body());
        if (! $document) return [];

        $icon = null;
        foreach ($document->getElementsByTagName('meta') as $meta) {
            if (strtolower($meta->getAttribute('property')) === 'og:image') {
                $icon = trim($meta->getAttribute('content'));
                break;
            }
        }
        $screenshots = [];
        foreach ($document->getElementsByTagName('img') as $image) {
            $url = trim($image->getAttribute('src'));
            $description = strtolower($image->getAttribute('alt').' '.$image->getAttribute('class'));
            if (str_starts_with($url, 'https://') && str_contains($description, 'screen')) $screenshots[] = $url;
        }

        return ['icon' => $icon, 'screenshots' => array_values(array_unique($screenshots))];
    }

    private function document(string $html): ?\DOMDocument
    {
        if (! class_exists(\DOMDocument::class)) return null;
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $loaded = $document->loadHTML($html, LIBXML_NONET | LIBXML_NOWARNING | LIBXML_NOERROR);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $loaded ? $document : null;
    }

    private function withQuery(string $url, array $parameters): string
    {
        $parts = parse_url($url);
        if (! is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) return $url;
        parse_str($parts['query'] ?? '', $query);
        $query = array_merge($query, $parameters);
        $rebuilt = $parts['scheme'].'://'.$parts['host'].($parts['path'] ?? '');
        if ($query !== []) $rebuilt .= '?'.http_build_query($query);
        if (isset($parts['fragment'])) $rebuilt .= '#'.$parts['fragment'];

        return $rebuilt;
    }

    /** @param array<int, mixed> $urls @return array{body:string,extension:string}|null */
    private function fetchFirst(array $urls): ?array
    {
        foreach (array_unique(array_filter($urls, static fn ($url): bool => is_string($url) && preg_match('#^https?://#i', $url) === 1)) as $url) {
            try {
                return $this->fetch($url);
            } catch (\Throwable) {
                // Try the next source. Store assets are preferred over AI links.
            }
        }

        return null;
    }

    /**
     * @return array{body: string, extension: string}
     */
    private function fetch(string $url): array
    {
        $limit = (int) config('ai-listings.image.max_bytes', 12 * 1024 * 1024);

        $response = Http::withHeaders(['User-Agent' => 'TrustLens-ListingBot/1.0'])
            ->timeout((int) config('ai-listings.image.timeout', 30))
            ->get($url);

        if ($response->failed()) {
            throw new RuntimeException('Could not download artwork (HTTP '.$response->status().'): '.$url);
        }

        $body = $response->body();

        if ($body === '' || strlen($body) > $limit) {
            throw new RuntimeException('Artwork was empty or too large: '.$url);
        }

        return ['body' => $body, 'extension' => $this->extension((string) $response->header('Content-Type'), $url)];
    }

    private function extension(string $contentType, string $url): string
    {
        $type = strtolower(trim(explode(';', $contentType)[0]));

        $map = [
            'image/png' => 'png',
            'image/jpeg' => 'jpg',
            'image/jpg' => 'jpg',
            'image/webp' => 'webp',
            'image/gif' => 'gif',
        ];

        if (isset($map[$type])) {
            return $map[$type];
        }

        $extension = strtolower((string) pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));

        if (in_array($extension, ['png', 'jpg', 'jpeg', 'webp', 'gif'], true)) {
            return $extension === 'jpeg' ? 'jpg' : $extension;
        }

        throw new RuntimeException('Artwork was not a usable image ('.$contentType.'): '.$url);
    }

    private function write(Filesystem $disk, string $path, string $body): void
    {
        $directory = dirname($path);
        if ($directory !== '.' && ! $disk->exists($directory)) {
            $disk->makeDirectory($directory);

            if (! $disk->exists($directory)) {
                throw new RuntimeException(
                    'Could not create artwork directory ['.$this->diskName().']: '.$directory
                    .'. Check that the configured disk root exists and is writable.'
                );
            }
        }

        try {
            $written = $disk->put($path, $body);
        } catch (\Throwable $error) {
            throw new RuntimeException(
                'Could not write artwork to ['.$this->diskName().']: '.$path.'. '.$error->getMessage(),
                previous: $error,
            );
        }

        if (! $written) {
            throw new RuntimeException(
                'Could not write artwork to ['.$this->diskName().']: '.$path
                .'. Check that the configured disk root is writable.'
            );
        }
    }
}

<?php

require_once __DIR__ . '/metadata.php';
require_once __DIR__ . '/search.php';
require_once __DIR__ . '/external-moves.php';
require_once __DIR__ . '/tags.php';
require_once __DIR__ . '/tag-rules.php';
require_once __DIR__ . '/bulk-editing.php';
require_once __DIR__ . '/bulk-moves.php';
require_once __DIR__ . '/duplicate-review.php';
require_once __DIR__ . '/saved-views.php';

const ITEMS_PER_PAGE = 15;
const MEDIA_TYPES = [
    'gif' => 'image/gif',
    'webm' => 'video/webm',
    'mp4' => 'video/mp4',
    'mkv' => 'video/x-matroska',
    'm4v' => 'video/mp4',
];

function isInPublicDocumentRoot(string $path): bool
{
    $configured = $_SERVER['DOCUMENT_ROOT'] ?? '';
    $documentRoot = $configured === '' ? false : realpath($configured);
    return $documentRoot !== false && ($path === $documentRoot
        || str_starts_with($path, rtrim($documentRoot, '/\\') . DIRECTORY_SEPARATOR));
}

function getMediaLibraryDirectory(): string
{
    $configured = getenv('MEDIA_LIBRARY_DIR');
    $directory = realpath($configured === false ? __DIR__ : $configured);
    if ($configured === '' || $directory === false || !is_dir($directory) || !is_readable($directory)) {
        throw new MediaLibraryUnavailable('The media library is unavailable.');
    }
    if (isInPublicDocumentRoot($directory)) {
        throw new RuntimeException('The media library must be outside the public document root.');
    }
    return $directory;
}

function resolveLibraryPath(string $directory, string $relative): ?string
{
    if ($relative === '') {
        return $directory;
    }
    if (strpbrk($relative, "\0\\:") !== false || array_intersect(explode('/', $relative), ['', '.', '..'])) {
        return null;
    }

    $prefix = rtrim($directory, '/\\') . DIRECTORY_SEPARATOR;
    $candidate = $prefix . str_replace('/', DIRECTORY_SEPARATOR, $relative);
    $resolved = realpath($candidate);
    if ($resolved === false || $resolved !== $candidate || is_link($candidate)) {
        return null;
    }
    return $resolved;
}

function relativeMediaPath(string $directory, string $path): string
{
    return str_replace(DIRECTORY_SEPARATOR, '/', substr($path, strlen(rtrim($directory, '/\\')) + 1));
}

function mediaType(string $path): ?string
{
    return MEDIA_TYPES[strtolower(pathinfo($path, PATHINFO_EXTENSION))] ?? null;
}

function gatherMediaFiles($path = '.', $recursive = true): array
{
    $path = realpath($path);
    if ($path === false || !is_dir($path)) {
        throw new RuntimeException('The media folder is unavailable.');
    }
    $directory = new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS);
    $entries = new RecursiveCallbackFilterIterator($directory, static function (SplFileInfo $entry): bool {
        $pathname = $entry->getPathname();
        return !$entry->isLink() && realpath($pathname) === $pathname
            && ($entry->isDir() || ($entry->isFile() && mediaType($pathname) !== null));
    });
    if ($recursive) {
        $entries = new RecursiveIteratorIterator($entries, RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD);
    }
    $files = [];
    foreach ($entries as $entry) {
        if ($entry->isFile()) {
            $files[] = $entry->getPathname();
        }
    }
    return $files;
}

function gatherMediaFolders(string $directory, bool $recursive = false): array
{
    $folders = [];
    foreach (new DirectoryIterator($directory) as $entry) {
        if (!$entry->isDot() && $entry->isDir() && !str_starts_with($entry->getFilename(), '.')
            && !isInPublicDocumentRoot($entry->getPathname())
            && resolveLibraryPath($directory, $entry->getFilename()) !== null) {
            $name = $entry->getFilename();
            $folders[] = $name;
            if ($recursive && is_readable($entry->getPathname())) {
                foreach (gatherMediaFolders($entry->getPathname(), true) as $child) {
                    $folders[] = $name . '/' . $child;
                }
            }
        }
    }
    natcasesort($folders);
    return $folders;
}

function seeded_shuffle(array $items, int $seed): array
{
    $items = array_values($items);
    mt_srand($seed);
    for ($i = count($items) - 1; $i > 0; $i--) {
        $j = mt_rand(0, $i);
        [$items[$i], $items[$j]] = [$items[$j], $items[$i]];
    }
    return $items;
}

function sort_by_time($items, $direction = SORT_ASC): array
{
    $timestamps = array_map('filemtime', $items);
    array_multisort($timestamps, $direction, $items, SORT_ASC, SORT_STRING);
    return $items;
}

function requireLibraryMediaFile(string $directory, string $file): string
{
    clearstatcache(true);
    $path = resolveLibraryPath($directory, $file);
    if ($path === null || !is_file($path) || mediaType($file) === null) {
        throw new DomainException('This media file is no longer available. Reload the gallery.');
    }
    return $path;
}

function mediaMoveDestination(string $directory, string $relative): string
{
    $parent = dirname($relative);
    $folder = resolveLibraryPath($directory, $parent === '.' ? '' : $parent);
    if ($folder === null || !is_dir($folder) || isInPublicDocumentRoot($folder)) {
        throw new DomainException('Choose an existing destination folder inside the media library.');
    }
    return rtrim($folder, '/\\') . DIRECTORY_SEPARATOR . basename($relative);
}

function mediaFileIdentity(?string $path): ?array
{
    return mediaIdentityFromStat($path === null ? false : @stat($path));
}

function mediaIdentityFromStat(array|false $stat): ?array
{
    if ($stat === false || ($stat['mode'] & 0170000) !== 0100000) {
        return null;
    }
    return ['device' => $stat['dev'], 'inode' => $stat['ino'], 'size' => $stat['size'], 'modified' => $stat['mtime'], 'links' => $stat['nlink']];
}

function sameMediaFile(array $file, array $record): bool
{
    return $file['inode'] !== 0 && $file['device'] === (int) $record['device'] && $file['inode'] === (int) $record['inode'];
}

function hasMediaFileIdentity(?string $path, array $identity): bool
{
    $file = mediaFileIdentity($path);
    return $file !== null && sameMediaFile($file, $identity);
}

function isCaseOnlyMediaRename(string $source, string $target): bool
{
    return $source !== $target && strcasecmp($source, $target) === 0
        && !is_link($target) && realpath($target) === $source;
}

function recoverMediaRelocation(string $directory): ?string
{
    $reader = openMediaMetadataDatabase($directory);
    if ($reader === null || pendingMediaRelocation($reader) === null) {
        return null;
    }
    unset($reader);

    return writeMediaMetadata($directory, static function (PDO $database) use ($directory): ?string {
        $move = pendingMediaRelocation($database);
        if ($move === null) {
            return null;
        }

        clearstatcache(true);
        $source = resolveLibraryPath($directory, $move['source']);
        try {
            $target = mediaMoveDestination($directory, $move['destination']);
            if ($move['bulk_item'] !== null) {
                checkPendingBulkMoveFolder($database, $directory, (int) $move['bulk_item'], $move['destination']);
            }
        } catch (DomainException $error) {
            // The destination may be temporarily unavailable. Preserve the intent.
            throw new DomainException('Restore the destination folder and reload to finish the pending move.');
        }
        $targetResolved = resolveLibraryPath($directory, $move['destination']);
        $sourceMatches = hasMediaFileIdentity($source, $move);
        $targetMatches = hasMediaFileIdentity($targetResolved, $move);

        $error = null;
        if ($sourceMatches && isCaseOnlyMediaRename($source, $target)) {
            // On case-insensitive volumes this is a case-only rename of the same file.
            if (!@rename($source, $target)) {
                $error = 'The rename failed. Close the file and try again.';
            }
        } elseif ($sourceMatches) {
            if (!$targetMatches && (@lstat($target) !== false || is_link($target))) {
                $error = 'A file or folder already uses that name.';
            } elseif (!$targetMatches && !@link($source, $target)) {
                $error = 'The move failed. Check write permissions and use a destination on the same volume that supports hard links.';
            } else {
                clearstatcache(true);
                if (!hasMediaFileIdentity(resolveLibraryPath($directory, $move['destination']), $move)) {
                    $error = 'The destination changed before the move could finish.';
                } elseif (hasMediaFileIdentity(resolveLibraryPath($directory, $move['source']), $move) && !@unlink($source)) {
                    if (!@unlink($target)) {
                        throw new DomainException('Close the file and reload to finish the pending move.');
                    }
                    $error = 'The original file could not be moved. Close it and try again.';
                }
            }
        } elseif (!$targetMatches) {
            $error = 'The original file could not be located to complete the move.';
        }

        $identity = null;
        if ($error === null) {
            $identity = mediaFileIdentity(resolveLibraryPath($directory, $move['destination']));
            if ($identity === null || !sameMediaFile($identity, $move)) {
                throw new DomainException('The destination could not be verified. Reload the gallery to finish the move.');
            }
            $record = mediaRecordAtPath($database, $move['source']);
            if ($record !== null) {
                recordMediaIdentity($database, $record['id'], $move['destination'], $identity);
            }
        }
        if ($move['bulk_item'] !== null) {
            finishBulkMoveItem($database, (int) $move['bulk_item'], $identity, $error);
        }
        $database->exec('DELETE FROM media_relocation WHERE id = 1');
        return $error;
    });
}

function validateMediaMoveName(string $file, string $name): void
{
    $invalidName = $name === '' || strpbrk($name, "\0/\\:") !== false || preg_match('/[\x00-\x1F\x7F]/', $name);
    if (PHP_OS_FAMILY === 'Windows') {
        $invalidName = $invalidName || strpbrk($name, '*?"<>|') !== false || rtrim($name, ' .') !== $name
            || preg_match('/^(CON|PRN|AUX|NUL|COM[1-9¹²³]|LPT[1-9¹²³])(?:\.|$)/iu', $name);
    }
    if ($invalidName || mediaType($file) === null
        || strcasecmp(pathinfo($name, PATHINFO_EXTENSION), pathinfo($file, PATHINFO_EXTENSION)) !== 0) {
        throw new DomainException('Enter a valid filename with the original extension.');
    }
}

function moveLibraryMediaFile(string $directory, string $file, string $folder, string $name, ?array $bulkItem = null): string
{
    validateMediaMoveName($file, $name);
    // Validate the user-supplied folder before dirname() can normalize it.
    if (resolveLibraryPath($directory, $folder) === null) {
        throw new DomainException('Choose an existing destination folder inside the media library.');
    }
    $destination = $folder === '' ? $name : $folder . '/' . $name;
    if ($destination === $file) {
        requireLibraryMediaFile($directory, $file);
        return $file;
    }

    $identity = writeMediaMetadata($directory, static function (PDO $database) use ($directory, $file, $destination, $bulkItem): ?array {
        if ($bulkItem !== null && !requireBulkMoveItem($database, $directory, $bulkItem, $file, $destination)) {
            return null;
        }
        requireNoPendingMediaRelocation($database);
        $source = requireLibraryMediaFile($directory, $file);
        $target = mediaMoveDestination($directory, $destination);
        if ((@lstat($target) !== false || is_link($target)) && !isCaseOnlyMediaRename($source, $target)) {
            throw new DomainException('A file or folder already uses that name.');
        }
        $statement = $database->prepare('SELECT 1 FROM media_metadata WHERE path = ?');
        $statement->execute([$destination]);
        if ($statement->fetchColumn() !== false) {
            throw new DomainException('That path already has saved details. Choose a different name or folder.');
        }
        $identity = mediaFileIdentity($source);
        if ($identity === null || $identity['inode'] === 0) {
            throw new DomainException('The filesystem could not identify the original file for a recoverable move.');
        }
        requireMatchingMediaRecord($database, $file, $identity);

        // Commit the intent before touching either file so a restart can finish the move.
        if ($bulkItem !== null && $identity !== $bulkItem['identity']) {
            throw new DomainException('The source file changed after preview.');
        }
        $statement = $database->prepare('INSERT INTO media_relocation (id, source, destination, device, inode, bulk_item) VALUES (1, ?, ?, ?, ?, ?)');
        $statement->execute([$file, $destination, $identity['device'], $identity['inode'], $bulkItem['id'] ?? null]);
        return $identity;
    });
    if ($identity === null) {
        return $destination;
    }
    $error = recoverMediaRelocation($directory);
    clearstatcache(true);
    if ($error !== null || !hasMediaFileIdentity(resolveLibraryPath($directory, $destination), $identity)) {
        throw new DomainException($error ?? 'The destination could not be confirmed. Reload the gallery.');
    }
    return $destination;
}

function galleryUrl(array $filters, array $changes = [], string $route = '/'): string
{
    $parameters = array_filter(array_replace($filters, $changes), static fn ($value) => $value !== null);
    return $route . ($parameters ? '?' . http_build_query($parameters, '', '&', PHP_QUERY_RFC3986) : '');
}

function galleryFilters(array $input): array
{
    $filters = [];
    foreach (['folder', 'query', 'tag', 'favorites', 'rating', 'marked', 'random', 'seed', 'newest', 'oldest', 'page'] as $key) {
        if (!array_key_exists($key, $input)) {
            continue;
        }
        if (!is_string($input[$key])) {
            throw new InvalidArgumentException('Invalid gallery filter.');
        }
        if ($input[$key] !== '' || in_array($key, ['random', 'newest', 'oldest'], true)) {
            $filters[$key] = $input[$key];
        }
    }
    if (isset($filters['rating']) && !preg_match('/^[1-5]$/D', $filters['rating'])) {
        throw new InvalidArgumentException('Invalid rating filter.');
    }
    if (isset($filters['seed']) && !preg_match('/^[0-9]{1,9}$/D', $filters['seed'])) {
        throw new InvalidArgumentException('Invalid shuffle seed.');
    }
    return $filters;
}

function gallerySortOrder(array $filters): string
{
    return match (true) {
        isset($filters['random']) => 'random',
        isset($filters['newest']) => 'newest',
        isset($filters['oldest']) => 'oldest',
        default => 'filename',
    };
}

function queryMediaGallery(string $directory, array $filters, array $terms): array
{
    $folder = resolveLibraryPath($directory, $filters['folder'] ?? '');
    if ($folder === null || !is_dir($folder)) {
        throw new InvalidArgumentException('The requested folder is unavailable.');
    }

    $paths = gatherMediaFiles($folder);
    sort($paths, SORT_STRING);
    $order = gallerySortOrder($filters);
    if ($order === 'random') {
        $paths = seeded_shuffle($paths, (int) ($filters['seed'] ?? 0));
    } elseif ($order !== 'filename') {
        $paths = sort_by_time($paths, $order === 'newest' ? SORT_DESC : SORT_ASC);
    }

    $pathTerms = [];
    $annotationTerms = [];
    foreach ($terms as $term) {
        if ($term['field'] === 'file' || $term['field'] === 'type') {
            $pathTerms[] = $term;
        } else {
            $annotationTerms[] = $term;
        }
    }
    $files = array_map(static fn ($path) => relativeMediaPath($directory, $path), $paths);
    if ($pathTerms) {
        $files = array_filter($files, static fn ($file) => gallerySearchMatches($pathTerms, $file, EMPTY_MEDIA_METADATA));
    }
    $annotations = null;
    if ($annotationTerms) {
        $annotations = getMediaMetadata($directory, array_values($files));
        $files = array_filter($files, static fn ($file) => gallerySearchMatches($annotationTerms, $file, $annotations[$file] ?? EMPTY_MEDIA_METADATA));
    }
    return [array_values($files), $annotations];
}

function galleryFingerprint(string $directory, array $filters, array $terms, array $files, string $tagRevision): string
{
    $keys = array_map('gallerySearchTermKey', $terms);
    sort($keys, SORT_STRING);
    $order = [gallerySortOrder($filters)];
    if ($order[0] === 'random') {
        $order[] = (int) ($filters['seed'] ?? 0);
    }
    return hash('sha256', serialize([$directory, $filters['folder'] ?? '', $order, $keys, $tagRevision]) . "\0" . implode("\0", $files));
}

function nextGalleryCursor(string $fingerprint, array $files, int $offset): ?string
{
    $end = $offset + ITEMS_PER_PAGE;
    return $end < count($files) ? $fingerprint . '.' . hash('sha256', $files[$end - 1]) : null;
}

function loadMediaBatch(string $directory, array $filters, string $cursor, ?array $terms = null): array
{
    if (!preg_match('/\A([0-9a-f]{64})\.([0-9a-f]{64})\z/', $cursor, $parts)) {
        throw new InvalidArgumentException('Invalid gallery cursor.');
    }
    $terms ??= gallerySearchTerms($filters);
    $tagRevision = tagCatalogRevision($directory);
    [$files, $annotations] = queryMediaGallery($directory, $filters, $terms);
    $fingerprint = galleryFingerprint($directory, $filters, $terms, $files, $tagRevision);
    if ($parts[1] !== $fingerprint) {
        throw new DomainException('The results have changed. Refresh to see the current order.');
    }

    $offset = null;
    foreach ($files as $index => $file) {
        if (hash('sha256', $file) === $parts[2]) {
            $offset = $index + 1;
            break;
        }
    }
    if ($offset === null || $offset % ITEMS_PER_PAGE !== 0 || $offset >= count($files)) {
        throw new InvalidArgumentException('Invalid gallery cursor.');
    }
    $batch = array_slice($files, $offset, ITEMS_PER_PAGE);
    $annotations ??= getMediaMetadata($directory, $batch);
    return [$batch, $annotations, intdiv($offset, ITEMS_PER_PAGE) + 1, nextGalleryCursor($fingerprint, $files, $offset)];
}

function loadMediaGallery(string $directory, array $filters, ?array $terms = null): array
{
    $terms ??= gallerySearchTerms($filters);
    $tagRevision = tagCatalogRevision($directory);
    [$files, $annotations] = queryMediaGallery($directory, $filters, $terms);
    $resultCount = count($files);
    $pageCount = (int) ceil($resultCount / ITEMS_PER_PAGE);
    $page = max(1, min((int) ($filters['page'] ?? 1), $pageCount));
    $offset = ($page - 1) * ITEMS_PER_PAGE;
    $pageFiles = array_slice($files, $offset, ITEMS_PER_PAGE);
    $annotations ??= getMediaMetadata($directory, $pageFiles);
    $cursor = nextGalleryCursor(galleryFingerprint($directory, $filters, $terms, $files, $tagRevision), $files, $offset);
    return [$pageFiles, gatherMediaFolders($directory), $page, $pageCount, $annotations, $cursor, $tagRevision, $resultCount];
}

function galleryTagSuggestions(string $directory, array $filters, array $terms): array
{
    [$files, $annotations] = queryMediaGallery($directory, $filters, $terms);
    $annotations ??= getMediaMetadata($directory, $files);
    $suggestions = [];
    foreach ($files as $file) {
        $item = $annotations[$file] ?? EMPTY_MEDIA_METADATA;
        foreach ([...$item['tags'], ...$item['inherited_tags']] as $tag) {
            if (!isset($suggestions[$tag])) {
                $term = ['field' => 'tag', 'value' => $tag, 'negated' => false];
                $suggestions[$tag] = [
                    'tag' => $tag, 'term' => formatGallerySearchTerm($term), 'count' => 0,
                    'aliases' => $item['tag_aliases'][$tag] ?? [],
                ];
            }
            $suggestions[$tag]['count']++;
        }
    }
    $suggestions = array_values($suggestions);
    usort($suggestions, static fn ($a, $b) => ($b['count'] <=> $a['count']) ?: strnatcasecmp($a['tag'], $b['tag']));
    return $suggestions;
}

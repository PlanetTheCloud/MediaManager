<?php

const SAVED_VIEW_NAME_MAX_LENGTH = 80;

function initializeSavedViews(PDO $database): void
{
    $database->exec(<<<'SQL'
        CREATE TABLE saved_views (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL COLLATE NOCASE UNIQUE,
            filters TEXT NOT NULL
        );
        SQL
    );
}

function readSavedViews(?PDO $database): array
{
    if ($database === null || getMediaMetadataSchemaVersion($database) < 7) {
        return [];
    }
    $views = $database->query('SELECT id, name, filters FROM saved_views ORDER BY name')->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
    return array_filter($views, static fn ($id) => is_int($id) && $id > 0, ARRAY_FILTER_USE_KEY);
}

function savedViewName(mixed $value): string
{
    $name = is_string($value) ? trim($value) : '';
    if (!preg_match('/\A[^\p{Cc}]{1,' . SAVED_VIEW_NAME_MAX_LENGTH . '}\z/u', $name)) {
        throw new InvalidArgumentException('Enter a view name up to ' . SAVED_VIEW_NAME_MAX_LENGTH . ' characters without control characters.');
    }
    return $name;
}

function savedViewId(mixed $value): int
{
    if (!is_string($value)
        || ($id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) === false) {
        throw new InvalidArgumentException('Choose a saved view.');
    }
    return $id;
}

function savedViewFolderAvailable(string $directory, array $filters): bool
{
    clearstatcache(true);
    $folder = resolveLibraryPath($directory, $filters['folder'] ?? '');
    return $folder !== null && is_dir($folder) && is_readable($folder) && !isInPublicDocumentRoot($folder);
}

function saveCurrentView(string $directory, string $name, array $filters): void
{
    gallerySearchTerms($filters);
    if (!savedViewFolderAvailable($directory, $filters)) {
        throw new DomainException('The selected folder is unavailable. Choose an available gallery folder and try again.');
    }
    unset($filters['page']);
    if (isset($filters['random']) && !isset($filters['seed'])) {
        $filters['seed'] = (string) random_int(1, 999999999);
    }
    $data = json_encode($filters, JSON_THROW_ON_ERROR);
    writeMediaMetadata($directory, static function (PDO $database) use ($name, $data): void {
        $statement = $database->prepare('INSERT INTO saved_views (name, filters) VALUES (?, ?) ON CONFLICT(name) DO NOTHING');
        $statement->execute([$name, $data]);
        if ($statement->rowCount() === 0) {
            throw new DomainException('A view with that name already exists.');
        }
    });
}

function editSavedView(string $directory, int $id, string $expectedName, ?string $name): void
{
    writeMediaMetadata($directory, static function (PDO $database) use ($id, $expectedName, $name): void {
        $read = $database->prepare('SELECT name FROM saved_views WHERE id = ?');
        $read->execute([$id]);
        if ($read->fetchColumn() !== $expectedName) {
            throw new DomainException('The saved view changed. Review the current views and try again.');
        }
        if ($name === null) {
            $database->prepare('DELETE FROM saved_views WHERE id = ?')->execute([$id]);
            return;
        }
        $update = $database->prepare('UPDATE OR IGNORE saved_views SET name = ? WHERE id = ?');
        $update->execute([$name, $id]);
        if ($update->rowCount() === 0) {
            throw new DomainException('A view with that name already exists.');
        }
    });
}

function handleSavedViews(string $directory, string $method): void
{
    if ($method === 'HEAD') {
        return;
    }
    $filters = galleryFilters($_GET);
    $url = galleryUrl($filters, [], '/views');
    $error = $fallback = null;
    $nameDraft = '';
    $views = readSavedViews(openMediaMetadataDatabase($directory));
    try {
        if ($method === 'POST') {
            $action = $_POST['action'] ?? null;
            if ($action === 'save') {
                $nameDraft = is_string($_POST['name'] ?? null) ? $_POST['name'] : '';
                saveCurrentView($directory, savedViewName($nameDraft), $filters);
            } elseif ($action === 'rename' || $action === 'delete') {
                editSavedView($directory, savedViewId($_POST['view'] ?? null), savedViewName($_POST['expectedName'] ?? null),
                    $action === 'rename' ? savedViewName($_POST['name'] ?? null) : null);
            } else {
                throw new InvalidArgumentException('Choose a saved-view action.');
            }
            header('Location: ' . galleryUrl($filters, ['notice' => $action], '/views'), true, 303);
            return;
        }
        if (isset($_GET['open'])) {
            $view = $views[savedViewId($_GET['open'])] ?? null;
            if ($view === null) {
                throw new DomainException('This saved view was removed.');
            }
            $savedFilters = json_decode($view['filters'], true, flags: JSON_THROW_ON_ERROR);
            if (!savedViewFolderAvailable($directory, $savedFilters)) {
                $fallback = galleryUrl($savedFilters, ['folder' => null]);
                throw new DomainException('The folder for “' . $view['name'] . '” is unavailable.');
            }
            header('Location: ' . galleryUrl($savedFilters), true, 302);
            return;
        }
    } catch (InvalidArgumentException | DomainException | JsonException $exception) {
        http_response_code($exception instanceof DomainException ? 409 : 400);
        $error = $exception instanceof JsonException ? 'The view contains unreadable filter data.' : $exception->getMessage();
        if ($method === 'POST') {
            $views = readSavedViews(openMediaMetadataDatabase($directory));
        }
    }

    $notice = $error === null ? match ($_GET['notice'] ?? null) {
        'save' => 'View saved.',
        'rename' => 'View renamed.',
        'delete' => 'View deleted.',
        default => null,
    } : null;
    $saveError = null;
    try {
        $terms = gallerySearchTerms($filters);
        if (!savedViewFolderAvailable($directory, $filters)) {
            $saveError = 'Choose an available gallery folder to save this view.';
        }
    } catch (InvalidArgumentException $exception) {
        $saveError = 'Fix the search in the gallery to save this view.';
    }
    renderSavedViews($filters, $views, $url, $error, $notice, $fallback, $nameDraft, $saveError, $terms ?? []);
}

function renderSavedViews(array $filters, array $views, string $url, ?string $error, ?string $notice, ?string $fallback,
    string $nameDraft, ?string $saveError, array $terms): void
{
    $back = escapeHtml(galleryUrl($filters));
    $actionUrl = escapeHtml($url);
    $sort = match (gallerySortOrder($filters)) {
        'random' => 'Randomized',
        'newest' => 'Newest first',
        'oldest' => 'Oldest first',
        default => 'Filename',
    };
    ?>
<!doctype html>
<html lang="en" data-bs-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Saved views · MediaManager</title>
    <link href="/assets/bootstrap.min.css" rel="stylesheet">
</head>
<body>
    <main class="container py-4">
        <header class="d-flex flex-wrap align-items-center justify-content-between gap-3 mb-3">
            <h1 class="h3 mb-0">Saved views</h1>
            <a class="btn btn-sm btn-outline-light" href="<?= $back ?>">Back to gallery</a>
        </header>
        <?php if ($error !== null) { ?>
            <div class="alert alert-danger" role="alert">
                <?= escapeHtml($error) ?>
                <?php if ($fallback !== null) { ?>
                    <a class="alert-link ms-1" href="<?= escapeHtml($fallback) ?>">Open search in All folders</a>
                <?php } ?>
            </div>
        <?php } elseif ($notice !== null) { ?>
            <p class="alert alert-success" role="status"><?= escapeHtml($notice) ?></p>
        <?php } ?>
        <section class="mb-4" id="save-view">
            <h2 class="h5">Save current view</h2>
            <?php if ($saveError !== null) { ?>
                <p class="text-body-secondary"><?= escapeHtml($saveError) ?></p>
            <?php } else { ?>
                <p class="text-body-secondary text-break">
                    <?= escapeHtml($filters['folder'] ?? 'All folders') ?> · <?= escapeHtml($sort) ?> ·
                    <?= $terms ? escapeHtml(formatGallerySearch($terms)) : 'Any clip' ?>
                </p>
                <form method="post" action="<?= $actionUrl ?>" class="d-flex flex-wrap gap-2 align-items-end">
                    <div>
                        <label for="new-view-name" class="form-label">View name</label>
                        <input class="form-control" id="new-view-name" name="name" required maxlength="<?= SAVED_VIEW_NAME_MAX_LENGTH ?>" value="<?= escapeHtml($nameDraft) ?>">
                    </div>
                    <button class="btn btn-primary" name="action" value="save">Save view</button>
                </form>
            <?php } ?>
        </section>
        <section aria-labelledby="saved-view-list">
            <h2 class="h5" id="saved-view-list">Your views</h2>
            <?php if (!$views) { ?>
                <p class="text-body-secondary">No saved views yet.</p>
            <?php } else { ?>
                <ul class="list-group">
                    <?php foreach ($views as $id => $view) { ?>
                        <?php
                        $name = escapeHtml($view['name']);
                        $viewId = escapeHtml((string) $id);
                        ?>
                        <li class="list-group-item d-flex flex-wrap align-items-end justify-content-between gap-2">
                            <a class="text-break align-self-center" href="<?= escapeHtml(galleryUrl($filters, ['open' => $id], '/views')) ?>"><?= $name ?></a>
                            <form method="post" action="<?= $actionUrl ?>" class="d-flex flex-wrap gap-2 align-items-end">
                                <input type="hidden" name="view" value="<?= $viewId ?>">
                                <input type="hidden" name="expectedName" value="<?= $name ?>">
                                <div>
                                    <label class="visually-hidden" for="view-name-<?= $viewId ?>">Name for <?= $name ?></label>
                                    <input class="form-control form-control-sm" id="view-name-<?= $viewId ?>" name="name" value="<?= $name ?>" required maxlength="<?= SAVED_VIEW_NAME_MAX_LENGTH ?>">
                                </div>
                                <button class="btn btn-sm btn-outline-light" name="action" value="rename" aria-label="Rename <?= $name ?>">Rename</button>
                                <button class="btn btn-sm btn-outline-danger" name="action" value="delete" formnovalidate aria-label="Delete <?= $name ?>">Delete</button>
                            </form>
                        </li>
                    <?php } ?>
                </ul>
            <?php } ?>
        </section>
    </main>
</body>
</html>
    <?php
}

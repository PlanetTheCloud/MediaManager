# MediaManager

View and manage videos and gifs in the browser. Designed to be standalone and works without internet connection.  
If you have a lot of video files and would like to view it from the browser in grid view, this is the repo you're looking for.  
This is mostly a PoC and can be implemented in other languages of your liking.  

## Setup

### 1. Install and check PHP

Install a supported PHP release for your operating system and make sure the `php` command is available in your terminal. MediaManager requires PHP 8.1 or newer with the `pdo_sqlite` extension. All browser assets are included. [PHP installation guide](https://www.php.net/manual/en/install.php) · [Supported PHP releases](https://www.php.net/supported-versions.php)

```sh
php -v
php --ri pdo_sqlite
```

The second command should report that the SQLite driver is enabled. If the extension is missing, use `php --ini` to locate the configuration your terminal uses, then enable or install PDO SQLite for that PHP installation. [PDO SQLite setup](https://www.php.net/manual/en/ref.pdo-sqlite.php)

### 2. Get the project files

Download and extract the ZIP from **Code → Download ZIP**, then open a terminal in the extracted folder that contains `router.php` and `assets/`. [MediaManager on GitHub](https://github.com/PlanetTheCloud/MediaManager)

If you use Git, clone the repository and enter its directory.

```sh
git clone https://github.com/PlanetTheCloud/MediaManager.git
cd MediaManager
```

### 3. Start the gallery

Replace the example path with an existing media folder outside `assets/`. For a first run, a folder containing a sample GIF or MP4 is enough. The folder needs write access if you want to save tags, ratings, or other edits.

**Windows PowerShell**

```powershell
$env:MEDIA_LIBRARY_DIR = 'E:\My Media'
php -S 127.0.0.1:8000 -t assets router.php
```

**macOS or Linux**

```sh
export MEDIA_LIBRARY_DIR="$HOME/Videos"
php -S 127.0.0.1:8000 -t assets router.php
```

Keep the terminal open and visit [http://127.0.0.1:8000/](http://127.0.0.1:8000/) in your browser. Your media should appear in the grid. Press **Ctrl+C** in the server terminal to stop it. To switch libraries, stop the server, set the new path, and run the command again.

The `-t assets` argument keeps the media directory outside the server's static document root. If `MEDIA_LIBRARY_DIR` is unset, the gallery uses the repository directory.

### If startup fails

- **PHP command unavailable**. Add the PHP directory to your `PATH` and open a new terminal. Run `php -v` again.
- **Port 8000 is in use**. Use another port, such as `8001`, in both the startup command and the browser address.
- **Media library unavailable or no clips appear**. Check that `MEDIA_LIBRARY_DIR` points to the intended, readable folder, that it contains a [supported file type](#supported-formats), and that you set the variable in the same terminal where you started PHP.

### Private libraries

For a private library, keep the media folder and a dedicated, unsynced browser profile on the same encrypted volume. Use the server command above to keep SQLite and its sidecars out of HTTP responses. To lock the library, close the browser profile, stop the server, and lock or dismount the volume.

## Single-file build

From the repository root, run `php build.php` to generate `MediaManager.php`. Copy the generated file beside your media. Follow the [PHP setup](#1-install-and-check-php) on the computer where you will run it. The styles and scripts are embedded in the file.

Open a terminal in the directory containing your copy of `MediaManager.php`. Start PHP with an empty document root outside the media library. Choose a different location for the document root if your temporary directory is inside the library.

**Windows PowerShell**

```powershell
$webRoot = Join-Path $env:TEMP 'MediaManager-webroot'
New-Item -ItemType Directory -Path $webRoot -Force | Out-Null
php -S 127.0.0.1:8000 -t "$webRoot" MediaManager.php
```

**macOS or Linux**

```sh
web_root=$(mktemp -d "${TMPDIR:-/tmp}/mediamanager-webroot.XXXXXX")
php -S 127.0.0.1:8000 -t "$web_root" MediaManager.php
```

Open [http://127.0.0.1:8000/](http://127.0.0.1:8000/). By default, the bundle browses the directory containing `MediaManager.php`. Set `MEDIA_LIBRARY_DIR` before starting the server to use a different directory. Metadata stays in `mediamanager.sqlite` in the selected library. The bundle treats a library folder named `assets` like any other media folder.

## Configuration
The `loader.php` is the main logic file where all the processing happens. At the top you can modify the following settings:
- `ITEMS_PER_PAGE`: Controls how many files to show per page.  

## Structure
```
.
├── assets/
│   ├── bootstrap.bundle.min.js
│   ├── bootstrap.min.css
│   ├── duplicate-review.js
│   ├── gallery.css
│   ├── gallery.js
│   └── search.js
├── build.php
├── bulk-editing.php
├── bulk-moves.php
├── duplicate-review.php
├── external-moves.php
├── index.php
├── loader.php
├── manage-tags.php
├── metadata.php
├── review-duplicates.php
├── router.php
├── saved-views.php
├── search.php
├── tag-rules.php
└── tags.php
```

## Dependencies
- Bootstrap 5.3.9

## Supported Formats
The following extension are supported:
- .webm
- .mp4
- .gif
- .mkv
- .m4v

The `MEDIA_TYPES` map in `loader.php` controls file discovery. Playback depends on the browser's support for the container and codecs.

## Search Feature

Use one search box to combine filename terms, tags, and media properties. Separate terms with spaces to require all of them. Prefix a term with `-` to exclude it, and use double quotes around a phrase.

- `demo -draft` searches relative paths.
- `file:"train yard"` searches for a phrase in the relative path.
- `subject:train -status:draft is:favorite rating:>=4 type:video` combines tags, favorite status, rating, and media type.
- `tag:"night train"`, `is:untagged`, and `is:unrated` find exact tags or clips that still need editing.
- `tag:type:video` searches for the literal tag `type:video`. Use `tag:` when a tag starts with a reserved field name.
- `rating:4` finds clips with exactly four stars. `is:marked` finds clips marked for deletion, and `type:gif` finds GIFs.

The reserved fields are `file`, `tag`, `type`, `is`, and `rating`. Other `namespace:value` terms match exact tags. Inside quotes, `\"` represents a double quote and `\\` represents a backslash.

Click a tag on a card to add it to your search, or click a filter chip to remove it. Tag suggestions show counts in the current results. Use the arrow keys to highlight a suggestion, **Tab** or **Enter** to insert it, and **Esc** to dismiss the list.

### Saved views

In the gallery, open **Saved views → Save current view**, enter a name, and save. Opening the named view restores its folder, search filters, and sort order from page one. Use **Manage saved views** to rename or delete a view. Views are stored in the current library's SQLite database and show results using the latest media and annotations.

**Untagged** and **Unrated favorites** start a new search within the current gallery folder. Switch to **All folders** to use either shortcut across the library.

## Browsing and playback

The grid loads more results as you scroll. Use **Load more** to request a batch manually or retry a failed load. Numbered pages are available with JavaScript disabled.

The browser generates still previews for nearby video tiles as you scroll. Clips that cannot be previewed show a play icon. MediaManager keeps the generated frames in the open page's memory.

Use **Animate GIF previews** to switch between animation and still frames on the current gallery page. With reduced motion enabled in your system settings, the gallery starts with still previews.

Open a tile to view it and use **Fullscreen** to expand the viewer. Use the arrow keys to move between clips, **Space** to play or pause, **F** to favorite, **1–5** to rate, **0** to clear the rating, and **T** to edit tags. **Esc** closes the active editor or viewer. Closing the viewer returns you to the opening card.

Tag drafts stay with each clip while the gallery page is open. Reopen **Edit tags** to resume a draft, choose **Save tags** to save it, or choose **Cancel** to discard it.

## Bulk editing

Choose **Select**, then check individual clips or use **Select loaded results**. You can keep selecting as you scroll. Choose an action and use **Preview** to review the files before applying it.

**Undo last bulk edit** reverses the latest batch of tag or deletion-mark changes, skipping assignments or marks that were edited afterward. For moves, the preview lists blocked files and leaves them selected. If a move stops partway through, use **Resume move batch** to continue from the last completed file.

## Duplicate review

Open **Find duplicates** and scan the selected gallery folder and its subfolders. The scan includes the whole selected folder even when a search narrows the gallery. Select **All folders** to scan the library, or choose a common parent to compare clips in sibling folders. The scan compares file bytes and counts hard links to the same file as one copy.

Choose two paths to compare, select an unmarked keeper, then check each copy you want to mark for deletion. **Undo** reverses the latest batch of marks. All files remain in place with their own tags, ratings, and favorites.

## Favorites, ratings, and tags

Open **Edit details** on a card. Check **Favorite**, choose a rating from one to five stars or **Unrated**, and enter one tag per line. Tags can use a namespace such as `subject:train`. Click **Save** to apply the edits. Clicking a tag on a card filters the gallery by that tag.

The first edit creates `mediamanager.sqlite` directly in the media library directory. SQLite may create temporary journal sidecars next to it. The app stores edits against the file's path relative to that directory.

### Manage tags

Open **Manage tags** to browse library-wide saved assignments, including clips awaiting reconnection. **Back to gallery** restores the folder, search, sort order, and page you came from. Click a tag to find its clips in the gallery. Use **Edit** to preview renames and merges or to manage aliases and parents. Renames and merges keep the old spelling as an alias by default. Aliases work in searches and exclusions. A clip also matches its tag's ancestors. The viewer lists inherited tags separately, and **Edit tags** changes its direct assignments.

Under **Tagging rules**, enter a folder, a case-sensitive filename fragment, and the tags to add. **Preview draft** checks the matches before you save the rule. Open **Preview saved rule** to review matches in the folder and its descendants before applying. **Undo application** removes the run's additions that still exist. A tag you remove and later re-add manually is preserved.

Tag relationships, rules, and undo records are stored in the library's SQLite database. Opening the manager reads the catalog. A rule preview scans its selected folder without saving the scan results.

## Move, rename, and mark for deletion

Open **Manage file** on a card. Choose an existing destination folder or leave it blank for the library root. Edit the filename while keeping its extension, then click **Move or rename**. The app carries tags, stars, favorites, and the deletion mark to the new path. Moves and renames use hard links for collision-safe file placement, so use a filesystem that supports them, such as NTFS, and keep both paths on the same volume. Use the gallery to preserve details when changing a path.

**Mark for deletion** records a reversible flag in SQLite and leaves the media file in place. Use the **Marked for deletion** filter to review flagged files, and **Clear deletion mark** to keep one. Existing databases are upgraded automatically when you make an edit. The database also stores the pending move record used to recover if the app is interrupted.

### Moves made in Explorer

Select a folder and click **Scan for moves**. The scan checks that folder and its descendants. To find a move between sibling folders, select their common parent. **All folders** checks the configured library root.

Run a scan before moving older annotated clips so MediaManager can record their file identities. An unambiguous same-volume match reconnects automatically. For unresolved records, enter the new path relative to the library and choose **Reconnect**. These actions update the library's SQLite catalog and leave the media files in place.

## Randomize Feature
Choose **Sort → Randomize** to shuffle the gallery. The generated seed in the URL preserves the order for the same set of files.

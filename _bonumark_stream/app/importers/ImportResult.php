<?php

require_once dirname(__DIR__) . '/importers.php';

class BMS_ImportResult
{
    /** Warnings kept from the start and from the end of a long list. */
    private const WARNINGS_KEPT = 100;

    public string $importerName;
    /**
     * The items, when the result holds them. With a preview writer, each item
     * goes to the database as it is added and this stays empty.
     *
     * @var list<BMS_ImportItem>
     */
    public array $items = [];
    /** @var list<string> the first warnings; see allWarnings() */
    public array $warnings = [];
    /** @var list<string> */
    public array $errors = [];
    /**
     * Media library files an importer staged for restore: the staging token,
     * where the export is kept, and, without a preview writer, one entry per
     * file. Empty for importers that restore no library.
     *
     * @var array{token?:string,archive?:array<string,mixed>,items?:list<array<string,mixed>>}
     */
    public array $mediaLibrary = [];
    /**
     * The revisions a Bonumark Full export carries, restored from the kept
     * export once its items are written: their count. Empty for importers
     * that restore no revisions.
     *
     * @var array{count?:int}
     */
    public array $revisions = [];
    /** @var array<string,array<string,true>> slugs of the items so far, by content type, without a writer */
    private array $slugs = ['stream' => [], 'page' => []];
    private ?BMS_ImportPreviewWriter $writer;
    private int $itemCount = 0;
    /** @var array<string,int> for bms_import_unique_generated_slug() */
    private array $nextNumbers = [];
    /** @var array{draft:int,scheduled:int} the items their source doesn't show to everyone */
    private array $notPublic = ['draft' => 0, 'scheduled' => 0];
    private int $mediaCount = 0;
    /** @var list<string> the latest warnings past the first WARNINGS_KEPT */
    private array $warningTail = [];
    private int $warningsOmitted = 0;

    public function __construct(string $importerName, ?BMS_ImportPreviewWriter $writer = null)
    {
        $this->importerName = $importerName;
        $this->writer = $writer;
    }

    /**
     * Add an item. A slug the import generated is changed, if it must be, so
     * that no earlier item of this import has it: two posts with the same
     * title, or two dated the same day, stay two posts.
     */
    public function addItem(BMS_ImportItem $item): void
    {
        $type = $item->contentType === 'page' ? 'page' : 'stream';
        $this->itemCount++;
        if ($item->metaValue('source_not_public') === '1') {
            $this->notPublic[bms_import_keeps_schedule($item) ? 'scheduled' : 'draft']++;
        }
        if ($this->writer !== null) {
            if ($item->slugGenerated) {
                $writer = $this->writer;
                $item->slug = bms_import_unique_generated_slug($item->slug, $type, static fn(string $candidate): bool => $writer->slugTaken($candidate, $type), $this->nextNumbers);
            }
            $this->writer->addItem($item);
            return;
        }
        if ($item->slugGenerated) {
            $taken = $type === 'page' ? $this->slugs['page'] + $this->slugs['stream'] : $this->slugs['stream'];
            $item->slug = bms_import_unique_generated_slug($item->slug, $type, $taken, $this->nextNumbers);
        }
        $this->slugs[$type][$item->slug] = true;
        $this->items[] = $item;
    }

    /** Say how many of the items added are not public in their source, and what the import makes of them. */
    public function addNotPublicWarning(): void
    {
        if ($this->notPublic['draft'] > 0) {
            $this->addWarning(number_format($this->notPublic['draft']) . ' item(s) are drafts, private, scheduled or not published in this file, so they import as drafts, whatever status you choose below, and stay private until you publish them.');
        }
        if ($this->notPublic['scheduled'] > 0) {
            $this->addWarning(number_format($this->notPublic['scheduled']) . ' item(s) are scheduled in this file. With Use detected status they stay scheduled; with any other choice they import as drafts.');
        }
    }

    /** How many items have been added. */
    public function itemCount(): int
    {
        return $this->itemCount;
    }

    /** Add one media library file the import restores during confirmation. */
    public function addMediaLibraryItem(array $media): void
    {
        $this->mediaCount++;
        if ($this->writer !== null) {
            $this->writer->addMedia($media);
            return;
        }
        $this->mediaLibrary['items'][] = $media;
    }

    /** How many media library files have been added. */
    public function mediaLibraryCount(): int
    {
        return $this->mediaCount;
    }

    /**
     * Add a warning. A long list keeps its first and its latest warnings,
     * so an importer's closing summary is never lost.
     */
    public function addWarning(string $warning): void
    {
        $warning = trim($warning);
        if ($warning === '') {
            return;
        }
        if (count($this->warnings) < self::WARNINGS_KEPT) {
            $this->warnings[] = $warning;
            return;
        }
        $this->warningTail[] = $warning;
        if (count($this->warningTail) > self::WARNINGS_KEPT) {
            array_shift($this->warningTail);
            $this->warningsOmitted++;
        }
    }

    /** @return list<string> every kept warning, with a note where some were left out */
    public function allWarnings(): array
    {
        $omitted = $this->warningsOmitted > 0
            ? [number_format($this->warningsOmitted) . ' more warning(s) like these are not shown.']
            : [];
        return array_merge($this->warnings, $omitted, $this->warningTail);
    }

    public function addError(string $error): void
    {
        $error = trim($error);
        if ($error !== '') {
            $this->errors[] = $error;
        }
    }

    public function hasItems(): bool
    {
        return $this->itemCount > 0;
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'importer' => $this->importerName,
            'items' => array_map(static fn(BMS_ImportItem $item): array => $item->toArray(), $this->items),
            'warnings' => $this->allWarnings(),
            'errors' => $this->errors,
            'media_library' => $this->mediaLibrary,
        ];
    }
}

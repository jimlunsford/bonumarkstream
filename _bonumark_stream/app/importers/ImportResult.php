<?php

class BMS_ImportResult
{
    public string $importerName;
    /** @var list<BMS_ImportItem> */
    public array $items = [];
    /** @var list<string> */
    public array $warnings = [];
    /** @var list<string> */
    public array $errors = [];
    /**
     * Media library files an importer staged for restore: the staging token
     * and one entry per file. Empty for importers that restore no library.
     *
     * @var array{token?:string,items?:list<array<string,mixed>>}
     */
    public array $mediaLibrary = [];
    /** @var array<string,array<string,true>> slugs of the items so far, by content type */
    private array $slugs = ['stream' => [], 'page' => []];

    public function __construct(string $importerName)
    {
        $this->importerName = $importerName;
    }

    /**
     * Add an item. A slug the import generated is changed, if it must be, so
     * that no earlier item of this import has it: two posts with the same
     * title, or two dated the same day, stay two posts.
     */
    public function addItem(BMS_ImportItem $item): void
    {
        $type = $item->contentType === 'page' ? 'page' : 'stream';
        if ($item->slugGenerated) {
            $taken = $type === 'page' ? $this->slugs['page'] + $this->slugs['stream'] : $this->slugs['stream'];
            $item->slug = bms_import_unique_generated_slug($item->slug, $type, $taken);
        }
        $this->slugs[$type][$item->slug] = true;
        $this->items[] = $item;
    }

    public function addWarning(string $warning): void
    {
        $warning = trim($warning);
        if ($warning !== '') {
            $this->warnings[] = $warning;
        }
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
        return count($this->items) > 0;
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'importer' => $this->importerName,
            'items' => array_map(static fn(BMS_ImportItem $item): array => $item->toArray(), $this->items),
            'warnings' => $this->warnings,
            'errors' => $this->errors,
            'media_library' => $this->mediaLibrary,
        ];
    }
}

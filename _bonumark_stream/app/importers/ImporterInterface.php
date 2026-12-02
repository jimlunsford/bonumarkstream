<?php

interface BMS_ImporterInterface
{
    public function label(): string;

    /** @param array<string,mixed> $file */
    public function canImport(array $file): bool;

    /**
     * Read the file into a preview. With $writer, each item goes to the
     * database as it is read, so a file of any number of items holds only
     * one batch of them in memory.
     *
     * @param array<string,mixed> $file
     */
    public function importPreview(array $file, ?BMS_ImportPreviewWriter $writer = null): BMS_ImportResult;
}

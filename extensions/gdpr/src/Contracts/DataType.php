<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Gdpr\Contracts;

interface DataType
{
    public static function dataType(): string;

    /**
     * Description of what this data type contains.
     */
    public static function exportDescription(): string;

    /**
     * Data to be added to the zipfile.
     *
     * @return array<string, string>|array<array<string, string>>|null
     *
     * - array<string, string>: Represents a single data set, e.g., ['filename.json' => '{...data...}']
     * - array<array<string, string>>: Represents multiple data sets, e.g., [['filename1.json' => '{...data1...}'], ['filename2.json' => '{...data2...}']]
     * - null: No data available for export.
     */
    public function export(): ?array;

    /**
     * Description of what happens to the data when it is anonymized.
     */
    public static function anonymizeDescription(): string;

    /**
     * Logic to anonymize the data.
     */
    public function anonymize(): void;

    /**
     * Description of what happens to the data when it is deleted.
     */
    public static function deleteDescription(): string;

    /**
     * Logic to delete the data.
     */
    public function delete(): void;

    /**
     * Keys within this data type that contain PII.
     * Used to redact sensitive fields when serializing for non-PII contexts
     * (e.g. anonymized event payloads to a message broker).
     *
     * @return string[]
     */
    public static function piiFields(): array;
}

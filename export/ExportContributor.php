<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\gdprTools\export;

use humhub\modules\user\models\User;

/**
 * A section of the export of the personal data of a user.
 *
 * The personal data are scattered across the tables of every module and no
 * export module can know them all: the core sections are contributors of
 * this module, and any other module can add its own by listening to
 * Exporter::EVENT_COLLECT_CONTRIBUTORS and adding an instance to the event.
 *
 * A contributor that throws degrades its own section to a note in the
 * index of the package: it never fails the export — a partial package
 * with an honest note beats no package.
 */
interface ExportContributor
{
    /** A short stable id, used as the name of the JSON file: "posts". */
    public function getId(): string;

    /** The title of the section in the index of the package. */
    public function getLabel(): string;

    /**
     * Whether the section can be exported on this platform (its module is
     * enabled, its tables exist). An unavailable section is listed in the
     * index as missing, with getUnavailableReason().
     */
    public function isAvailable(): bool;

    public function getUnavailableReason(): string;

    /**
     * Collects the data of the user into the package: one or more JSON
     * files through $writer->json(), the binaries through $writer->file().
     */
    public function collect(User $user, PackageWriter $writer): void;
}

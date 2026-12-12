<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\gdprTools\export;

use yii\base\Event;

/**
 * The event other modules listen to, to add their sections to the export.
 */
class ContributorsEvent extends Event
{
    /** @var ExportContributor[] */
    public array $contributors = [];
}

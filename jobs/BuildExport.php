<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\gdprTools\jobs;

use humhub\modules\gdprTools\services\Exports;
use humhub\modules\queue\LongRunningActiveJob;

/**
 * Assembles one export in the queue: the package of a large account takes
 * time and must not run in the request of the user.
 */
class BuildExport extends LongRunningActiveJob
{
    public int $exportId = 0;

    /**
     * Never throws: Exports::build() marks a failed export with its
     * reason, and the user can ask again — a retry of the queue would
     * only repeat the failure.
     */
    public function run()
    {
        Exports::build($this->exportId);
    }

}
